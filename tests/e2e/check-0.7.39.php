<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.39 (a share image with no file at the share size prints the
// full file's real width and height) against real WordPress + MySQL 8.4 and real
// uploads. ONLY against the throwaway site from tests/e2e/setup.sh: it uploads
// images and creates pages.
//
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.39.php seed
//   (serve the site: php -S localhost:<port> -t <scratch>/wp tests/e2e/router.php)
//   wp … eval-file tests/e2e/check-0.7.39.php check      GETs each page, logged out
//   wp … eval-file tests/e2e/check-0.7.39.php cleanup
// Each phase ends with "E2E ALL PASS" or "E2E FAILED".

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

const E2E_OPTION = 'e2e_739_state';

function e2e_upload( string $name, int $w, int $h ): int {
	$im = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, $w - 1, $h - 1, imagecolorallocate( $im, 91, 140, 62 ) );
	$tmp = wp_tempnam( $name );
	str_ends_with( $name, '.webp' ) ? imagewebp( $im, $tmp ) : imagejpeg( $im, $tmp, 80 );
	$id = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $tmp ], 0, null, [ 'post_title' => 'E2E 739 ' . $name ] );
	if ( is_wp_error( $id ) ) {
		e2e_check( "upload {$name}", false, $id->get_error_message() );
		return 0;
	}
	return (int) $id;
}

function e2e_sizes( int $id ): array {
	return array_keys( (array) ( wp_get_attachment_metadata( $id )['sizes'] ?? [] ) );
}

function e2e_seed(): void {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	// Big enough for every share size: the control.
	$big = e2e_upload( 'e2e739-big.jpg', 1600, 1067 );
	// Smaller than 1200x630, with upscale_crops on (the default): crops are made.
	$upscaled = e2e_upload( 'e2e739-upscaled.webp', 1000, 667 );
	// The same size, its crops gone, as for an image uploaded before Heirloom.
	$stripped = e2e_upload( 'e2e739-stripped.webp', 1000, 667 );
	$meta     = wp_get_attachment_metadata( $stripped );
	foreach ( [ 'heirloom_og', 'heirloom_twitter' ] as $size ) {
		if ( isset( $meta['sizes'][ $size ] ) ) {
			@unlink( path_join( dirname( get_attached_file( $stripped ) ), $meta['sizes'][ $size ]['file'] ) );
			unset( $meta['sizes'][ $size ] );
		}
	}
	wp_update_attachment_metadata( $stripped, $meta );
	// The same size uploaded with upscale_crops off: core trims it to a 1000x630
	// share crop (only the height is over), and makes no 1600x900 one.
	remove_all_filters( 'image_resize_dimensions' );
	$plain = e2e_upload( 'e2e739-plain.webp', 1000, 667 );

	e2e_check( 'big has the share crops', ! array_diff( [ 'heirloom_og', 'heirloom_twitter' ], e2e_sizes( $big ) ), wp_json_encode( e2e_sizes( $big ) ) );
	e2e_check( 'upscaled has the share crops', ! array_diff( [ 'heirloom_og', 'heirloom_twitter' ], e2e_sizes( $upscaled ) ), wp_json_encode( e2e_sizes( $upscaled ) ) );
	e2e_check( 'stripped has no share crop', ! array_intersect( [ 'heirloom_og', 'heirloom_twitter' ], e2e_sizes( $stripped ) ), wp_json_encode( e2e_sizes( $stripped ) ) );
	e2e_check( 'plain has a share crop but no X crop', in_array( 'heirloom_og', e2e_sizes( $plain ), true ) && ! in_array( 'heirloom_twitter', e2e_sizes( $plain ), true ), wp_json_encode( e2e_sizes( $plain ) ) );

	$pages = [];
	$page  = static function ( string $slug, string $content = '' ) use ( &$pages ): int {
		$pages[ $slug ] = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "E2E 739 {$slug}", 'post_name' => "e2e-739-{$slug}", 'post_content' => wp_slash( $content ) ] );
		return $pages[ $slug ];
	};
	set_post_thumbnail( $page( 'big' ), $big );
	set_post_thumbnail( $page( 'upscaled' ), $upscaled );
	set_post_thumbnail( $page( 'stripped' ), $stripped );
	set_post_thumbnail( $page( 'plain' ), $plain );
	update_post_meta( $page( 'override' ), '_heirloom_seo_og_image', (string) $stripped );
	$page( 'content', "<!-- wp:image {\"id\":{$stripped}} --><figure class=\"wp-block-image\"><img src=\"" . wp_get_attachment_url( $stripped ) . "\" alt=\"\" class=\"wp-image-{$stripped}\"/></figure><!-- /wp:image -->" );

	$crop = static fn( int $id, string $size ): array => array_slice( wp_get_attachment_image_src( $id, $size ), 0, 3 );
	$full = static fn( int $id ): array => [ wp_get_attachment_url( $id ), (int) wp_get_attachment_metadata( $id )['width'], (int) wp_get_attachment_metadata( $id )['height'] ];
	update_option(
		E2E_OPTION,
		[
			'pages'  => $pages,
			'expect' => [
				'big'      => [ 'og' => $crop( $big, 'heirloom_og' ), 'full' => $full( $big ) ],
				'upscaled' => [ 'og' => $crop( $upscaled, 'heirloom_og' ), 'full' => $full( $upscaled ) ],
				'stripped' => [ 'og' => $full( $stripped ), 'full' => $full( $stripped ) ],
				'plain'    => [ 'og' => $crop( $plain, 'heirloom_og' ), 'full' => $full( $plain ) ],
				'override' => [ 'og' => $full( $stripped ), 'full' => $full( $stripped ) ],
				'content'  => [ 'og' => $full( $stripped ), 'full' => $full( $stripped ) ],
			],
		],
		false
	);
	e2e_check( 'the control crop is 1200x630', [ 1200, 630 ] === array_slice( $crop( $big, 'heirloom_og' ), 1 ) );
	e2e_check( 'the upscaled crop is 1200x630', [ 1200, 630 ] === array_slice( $crop( $upscaled, 'heirloom_og' ), 1 ) );
	e2e_check( 'the plain crop is 1000x630', [ 1000, 630 ] === array_slice( $crop( $plain, 'heirloom_og' ), 1 ) );
	e2e_check( 'the small files are 1000x667', [ 1000, 667 ] === array_slice( $full( $plain ), 1 ) && [ 1000, 667 ] === array_slice( $full( $stripped ), 1 ) );
}

/** @return array{og:array{0:string,1:int,2:int},primary:array{0:string,1:int,2:int},html:bool} */
function e2e_tags( int $page_id ): array {
	$html = (string) @file_get_contents( get_permalink( $page_id ), false, stream_context_create( [ 'http' => [ 'timeout' => 30 ] ] ) );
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
		'html'    => '' !== $html,
	];
}

function e2e_after(): void {
	$state = get_option( E2E_OPTION );
	foreach ( $state['expect'] as $slug => $want ) {
		$got = e2e_tags( (int) $state['pages'][ $slug ] );
		e2e_check( "{$slug}: page served", $got['html'] );
		e2e_check( "{$slug}: og:image and its real size", $want['og'] === $got['og'], wp_json_encode( [ 'want' => $want['og'], 'got' => $got['og'] ] ) );
		e2e_check( "{$slug}: schema #primaryimage", $want['full'] === $got['primary'], wp_json_encode( $got['primary'] ) );
	}
}

function e2e_cleanup(): void {
	$state = get_option( E2E_OPTION );
	foreach ( (array) ( $state['pages'] ?? [] ) as $id ) {
		wp_delete_post( (int) $id, true );
	}
	foreach ( get_posts( [ 'post_type' => 'attachment', 'post_status' => 'any', 's' => 'E2E 739', 'numberposts' => -1, 'fields' => 'ids' ] ) as $id ) {
		wp_delete_attachment( (int) $id, true );
	}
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
