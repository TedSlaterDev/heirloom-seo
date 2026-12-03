<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.40 (an image ID that names no image no longer stops the share-
// image fallbacks) against real WordPress + MySQL 8.4 and real uploads. ONLY
// against the throwaway site from tests/e2e/setup.sh: it uploads and deletes
// images, creates posts, and overwrites the plugin's settings and site_icon.
//
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.40.php seed
//   (serve the site: php -S localhost:<port> -t <scratch>/wp tests/e2e/router.php)
//   wp … eval-file tests/e2e/check-0.7.40.php check      GETs each post, logged out
//   wp … eval-file tests/e2e/check-0.7.40.php cleanup
// Each phase ends with "E2E ALL PASS" or "E2E FAILED".
use OrchardGrove\HeirloomSeo\Settings\Options;

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

const E2E_OPTION = 'e2e_740_state';

function e2e_upload( string $name, int $w, int $h ): int {
	$im = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, $w - 1, $h - 1, imagecolorallocate( $im, 91, 140, 62 ) );
	$tmp = wp_tempnam( $name );
	imagejpeg( $im, $tmp, 80 );
	$id = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $tmp ], 0, null, [ 'post_title' => 'E2E 740 ' . $name ] );
	if ( is_wp_error( $id ) ) {
		e2e_check( "upload {$name}", false, $id->get_error_message() );
		return 0;
	}
	return (int) $id;
}

function e2e_set_default( int $id ): void {
	$all                            = (array) get_option( Options::OPTION, [] );
	$all['social']                  = (array) ( $all['social'] ?? [] );
	$all['social']['default_image'] = $id;
	update_option( Options::OPTION, $all );
}

function e2e_seed(): void {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$default  = e2e_upload( 'e2e740-default.jpg', 1600, 1067 );
	$featured = e2e_upload( 'e2e740-featured.jpg', 1600, 1067 );
	$inline   = e2e_upload( 'e2e740-inline.jpg', 1600, 1067 );
	$icon     = e2e_upload( 'e2e740-icon.jpg', 512, 512 );
	$gone     = e2e_upload( 'e2e740-gone.jpg', 1600, 1067 );
	wp_delete_attachment( $gone, true ); // Deleted from the Media Library; posts keep pointing at it.
	e2e_check( 'the deleted attachment is gone', null === get_post( $gone ) && false === wp_get_attachment_image_src( $gone, 'full' ) );

	e2e_set_default( $default );
	e2e_check( 'the default share image is set', $default === (int) ( new Options() )->get( 'social.default_image' ) );

	$posts = [];
	$post  = static function ( string $slug, string $content = '' ) use ( &$posts ): int {
		$posts[ $slug ] = (int) wp_insert_post( [ 'post_status' => 'publish', 'post_title' => "E2E 740 {$slug}", 'post_name' => "e2e-740-{$slug}", 'post_content' => wp_slash( $content ) ] );
		return $posts[ $slug ];
	};
	$other = $post( 'healthy' );
	set_post_thumbnail( $other, $featured );
	// update_post_meta, not set_post_thumbnail(): that refuses an ID with no image,
	// but imports and deletions leave such IDs behind.
	update_post_meta( $post( 'gone-thumb' ), '_thumbnail_id', (string) $gone );
	update_post_meta( $post( 'gone-thumb-content', "<!-- wp:image {\"id\":{$inline}} --><figure class=\"wp-block-image\"><img src=\"" . wp_get_attachment_url( $inline ) . "\" alt=\"\" class=\"wp-image-{$inline}\"/></figure><!-- /wp:image -->" ), '_thumbnail_id', (string) $gone );
	update_post_meta( $post( 'post-as-thumb' ), '_thumbnail_id', (string) $other );
	$override = $post( 'gone-override' );
	set_post_thumbnail( $override, $featured );
	update_post_meta( $override, '_heirloom_seo_og_image', (string) $gone );
	update_post_meta( $post( 'zero-override' ), '_heirloom_seo_og_image', '0' );

	$og   = static fn( int $id ): array => array_slice( wp_get_attachment_image_src( $id, 'heirloom_og' ), 0, 3 );
	$full = static fn( int $id ): array => array_slice( wp_get_attachment_image_src( $id, 'full' ), 0, 3 );
	update_option(
		E2E_OPTION,
		[
			'posts'   => $posts,
			'ids'     => compact( 'default', 'featured', 'inline', 'icon', 'gone' ),
			'expect'  => [
				'healthy'            => [ $og( $featured ), $full( $featured ) ],
				'gone-thumb'         => [ $og( $default ), $full( $default ) ],
				'gone-thumb-content' => [ $og( $inline ), $full( $inline ) ],
				'post-as-thumb'      => [ $og( $default ), $full( $default ) ],
				'gone-override'      => [ $og( $featured ), $full( $featured ) ],
				'zero-override'      => [ $og( $default ), $full( $default ) ],
			],
			'icon'    => [ $og( $icon ), $full( $icon ) ],
		],
		false
	);
}

/** @return array{og:array{0:string,1:int,2:int},primary:array{0:string,1:int,2:int},html:bool} */
function e2e_tags( int $post_id ): array {
	$html = (string) @file_get_contents( get_permalink( $post_id ), false, stream_context_create( [ 'http' => [ 'timeout' => 30 ] ] ) );
	$prop = static fn( string $name ): string => preg_match( '/<meta property="' . preg_quote( $name, '/' ) . '" content="([^"]*)"/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5 ) : '';
	$primary = [ '', 0, 0 ];
	if ( preg_match( '#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m ) ) {
		foreach ( (array) ( json_decode( $m[1], true )['@graph'] ?? [] ) as $node ) {
			if ( str_ends_with( (string) ( $node['@id'] ?? '' ), '#primaryimage' ) ) {
				$primary = [ (string) $node['url'], (int) ( $node['width'] ?? 0 ), (int) ( $node['height'] ?? 0 ) ];
			}
		}
	}
	return [
		'og'      => [ $prop( 'og:image' ), (int) $prop( 'og:image:width' ), (int) $prop( 'og:image:height' ) ],
		'primary' => $primary,
		'html'    => str_contains( $html, 'og:title' ),
	];
}

function e2e_compare( string $label, array $want, array $got ): void {
	e2e_check( "{$label}: page served", $got['html'] );
	e2e_check( "{$label}: og:image", $want[0] === $got['og'], wp_json_encode( [ 'want' => $want[0], 'got' => $got['og'] ] ) );
	e2e_check( "{$label}: schema #primaryimage", $want[1] === $got['primary'], wp_json_encode( [ 'want' => $want[1], 'got' => $got['primary'] ] ) );
}

function e2e_after(): void {
	$state = get_option( E2E_OPTION );
	foreach ( $state['expect'] as $slug => $want ) {
		e2e_compare( $slug, $want, e2e_tags( (int) $state['posts'][ $slug ] ) );
	}

	// A default share image that was deleted gives way to the site icon.
	e2e_set_default( (int) $state['ids']['gone'] );
	update_option( 'site_icon', (int) $state['ids']['icon'] );
	e2e_compare( 'gone-thumb, default deleted too', $state['icon'], e2e_tags( (int) $state['posts']['gone-thumb'] ) );
	e2e_set_default( (int) $state['ids']['default'] );
	delete_option( 'site_icon' );
}

function e2e_cleanup(): void {
	$state = get_option( E2E_OPTION );
	foreach ( (array) ( $state['posts'] ?? [] ) as $id ) {
		wp_delete_post( (int) $id, true );
	}
	foreach ( get_posts( [ 'post_type' => 'attachment', 'post_status' => 'any', 's' => 'E2E 740', 'numberposts' => -1, 'fields' => 'ids' ] ) as $id ) {
		wp_delete_attachment( (int) $id, true );
	}
	e2e_set_default( 0 );
	delete_option( 'site_icon' );
	delete_option( E2E_OPTION );
	e2e_check( 'cleaned up', false === get_option( E2E_OPTION ) );
}

$phase = $args[0] ?? '';
match ( $phase ) {
	'seed'    => e2e_seed(),
	'check'   => e2e_after(),
	'cleanup' => e2e_cleanup(),
	default   => e2e_check( 'phase given (seed, check or cleanup)', false, $phase ),
};
echo ( $GLOBALS['e2e_fails'] ?? 0 ) ? "E2E FAILED\n" : "E2E ALL PASS\n";
