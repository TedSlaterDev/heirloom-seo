<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.38 (a content image used as the share image gets its size)
// against real WordPress + MySQL 8.4 and real uploads. ONLY against the throwaway
// site from tests/e2e/setup.sh: it uploads images, writes a file into uploads and
// creates pages.
//
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.38.php seed
//   (serve the site: php -S localhost:<port> -t <scratch>/wp tests/e2e/router.php)
//   wp … eval-file tests/e2e/check-0.7.38.php check      GETs each page, logged out
//   wp … eval-file tests/e2e/check-0.7.38.php old        the same pages under 0.7.37
//                                                         code: the bug, reproduced
//   wp … eval-file tests/e2e/check-0.7.38.php cleanup
// Each phase ends with "E2E ALL PASS" or "E2E FAILED".

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

const E2E_OPTION   = 'e2e_738_state';
const E2E_EXTERNAL = 'https://cdn.example.net/e2e/pic.jpg';

function e2e_image_file( string $name, int $w, int $h ): string {
	$im = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, $w - 1, $h - 1, imagecolorallocate( $im, 91, 140, 62 ) );
	$tmp = wp_tempnam( $name );
	str_ends_with( $name, '.webp' ) ? imagewebp( $im, $tmp ) : imagejpeg( $im, $tmp, 80 );
	return $tmp;
}

function e2e_upload( string $name, int $w, int $h ): int {
	$id = media_handle_sideload( [ 'name' => $name, 'tmp_name' => e2e_image_file( $name, $w, $h ) ], 0, null, [ 'post_title' => 'E2E 738 ' . $name ] );
	if ( is_wp_error( $id ) ) {
		e2e_check( "upload {$name}", false, $id->get_error_message() );
		return 0;
	}
	update_post_meta( $id, '_wp_attachment_image_alt', 'Alt of ' . $name );
	return (int) $id;
}

function e2e_seed(): void {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$photo = e2e_upload( 'e2e738-photo.jpg', 1600, 1067 );
	$big   = e2e_upload( 'e2e738-big.jpg', 3000, 2000 );     // Over 2560 px: core files it as "-scaled".
	$hero  = e2e_upload( 'e2e738-hero.webp', 1200, 800 );
	$up    = wp_get_upload_dir();

	$loose_rel = $up['subdir'] . '/e2e738-loose.jpg';        // In uploads, but not in the media library.
	copy( e2e_image_file( 'loose.jpg', 1000, 500 ), $up['basedir'] . $loose_rel );

	$photo_large = wp_get_attachment_image_src( $photo, 'large' )[0];
	$photo_full  = wp_get_attachment_url( $photo );
	$big_large   = wp_get_attachment_image_src( $big, 'large' )[0];
	$big_full    = wp_get_attachment_url( $big );
	$hero_full   = wp_get_attachment_url( $hero );
	e2e_check( 'photo has a 1024 px size', str_ends_with( $photo_large, '-1024x683.jpg' ), $photo_large );
	e2e_check( 'big is filed as -scaled', str_ends_with( $big_full, '-scaled.jpg' ), $big_full );
	e2e_check( "big's sizes are named from the original", str_ends_with( $big_large, 'e2e738-big-1024x683.jpg' ), $big_large );
	foreach ( [ $photo, $big, $hero ] as $id ) {
		$meta = wp_get_attachment_metadata( $id );
		e2e_check( "attachment {$id} has the 1200x630 share size", isset( $meta['sizes']['heirloom_og'] ), wp_json_encode( array_keys( $meta['sizes'] ?? [] ) ) );
	}

	$pages = [
		'core-class'   => "<!-- wp:image {\"id\":{$photo},\"sizeSlug\":\"large\"} --><figure class=\"wp-block-image size-large\"><img src=\"{$photo_large}\" alt=\"\" class=\"wp-image-{$photo}\"/></figure><!-- /wp:image -->",
		'gb-media-id'  => "<!-- wp:generateblocks/media {\"uniqueId\":\"e2e73801\",\"tagName\":\"img\",\"mediaId\":{$photo},\"htmlAttributes\":{\"src\":\"{$photo_full}\",\"alt\":\"x\"}} --><img class=\"gb-media-e2e73801\" src=\"{$photo_full}\" alt=\"x\"/><!-- /wp:generateblocks/media -->",
		'bare-sized'   => "<!-- wp:html --><p>Intro</p><img src=\"{$photo_large}\" alt=\"Tag alt\"><!-- /wp:html -->",
		'bare-big-sz'  => "<!-- wp:html --><img src=\"{$big_large}\"><!-- /wp:html -->",
		'bare-scaled'  => "<!-- wp:html --><img src=\"{$big_full}\"><!-- /wp:html -->",
		'gb-no-id'     => "<!-- wp:generateblocks/media {\"uniqueId\":\"e2e73802\",\"tagName\":\"img\",\"htmlAttributes\":{\"alt\":\"Hero alt\",\"src\":\"{$hero_full}\",\"width\":\"1536\",\"height\":\"1024\"}} --><img class=\"gb-media-e2e73802\" alt=\"Hero alt\" src=\"{$hero_full}\" width=\"1536\" height=\"1024\"/><!-- /wp:generateblocks/media -->",
		'loose-file'   => "<!-- wp:html --><img src=\"{$up['baseurl']}{$loose_rel}\" alt=\"Loose &amp; local\"><!-- /wp:html -->",
		'external'     => '<!-- wp:html --><img src="' . E2E_EXTERNAL . '" alt="Elsewhere"><!-- /wp:html -->',
	];
	$ids = [];
	foreach ( $pages as $slug => $content ) {
		$ids[ $slug ] = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "E2E 738 {$slug}", 'post_name' => "e2e-738-{$slug}", 'post_content' => wp_slash( $content ) ] );
		e2e_check( "page {$slug} has no featured image", $ids[ $slug ] > 0 && ! has_post_thumbnail( $ids[ $slug ] ) );
	}

	$src = static fn( int $id, string $size ): array => array_slice( wp_get_attachment_image_src( $id, $size ), 0, 3 );
	update_option(
		E2E_OPTION,
		[
			'pages'  => $ids,
			'loose'  => $up['basedir'] . $loose_rel,
			'expect' => [
				'photo' => [ 'og' => $src( $photo, 'heirloom_og' ), 'tw' => $src( $photo, 'heirloom_twitter' )[0], 'full' => $src( $photo, 'full' ), 'alt' => 'Alt of e2e738-photo.jpg' ],
				'big'   => [ 'og' => $src( $big, 'heirloom_og' ), 'tw' => $src( $big, 'heirloom_twitter' )[0], 'full' => $src( $big, 'full' ), 'alt' => 'Alt of e2e738-big.jpg' ],
				'hero'  => [ 'og' => $src( $hero, 'heirloom_og' ), 'tw' => $src( $hero, 'heirloom_twitter' )[0], 'full' => $src( $hero, 'full' ), 'alt' => 'Alt of e2e738-hero.webp' ],
				'loose' => [ 'og' => [ $up['baseurl'] . $loose_rel, 1000, 500 ], 'tw' => $up['baseurl'] . $loose_rel, 'full' => [ $up['baseurl'] . $loose_rel, 1000, 500 ], 'alt' => 'Loose & local' ],
				'ext'   => [ 'og' => [ E2E_EXTERNAL, 0, 0 ], 'tw' => E2E_EXTERNAL, 'full' => [ E2E_EXTERNAL, 0, 0 ], 'alt' => 'Elsewhere' ],
			],
		],
		false
	);
}

/** @return array{og:array{0:string,1:int,2:int},alt:string,tw:string,primary:array{0:string,1:int,2:int}} */
function e2e_tags( int $page_id ): array {
	$html = (string) @file_get_contents( get_permalink( $page_id ), false, stream_context_create( [ 'http' => [ 'timeout' => 30 ] ] ) );
	$prop = static function ( string $attr, string $name ) use ( $html ): string {
		return preg_match( '/<meta ' . $attr . '="' . preg_quote( $name, '/' ) . '" content="([^"]*)"/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5 ) : '';
	};
	$primary = [ '', 0, 0 ];
	if ( preg_match( '#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m ) ) {
		foreach ( (array) ( json_decode( $m[1], true )['@graph'] ?? [] ) as $node ) {
			if ( str_ends_with( (string) ( $node['@id'] ?? '' ), '#primaryimage' ) ) {
				$primary = [ (string) $node['url'], (int) ( $node['width'] ?? 0 ), (int) ( $node['height'] ?? 0 ) ];
			}
		}
	}
	return [
		'og'      => [ $prop( 'property', 'og:image' ), (int) $prop( 'property', 'og:image:width' ), (int) $prop( 'property', 'og:image:height' ) ],
		'alt'     => $prop( 'property', 'og:image:alt' ),
		'tw'      => $prop( 'name', 'twitter:image' ),
		'primary' => $primary,
		'html'    => '' !== $html,
	];
}

function e2e_after(): void {
	$state = get_option( E2E_OPTION );
	$which = [ 'core-class' => 'photo', 'gb-media-id' => 'photo', 'bare-sized' => 'photo', 'bare-big-sz' => 'big', 'bare-scaled' => 'big', 'gb-no-id' => 'hero', 'loose-file' => 'loose', 'external' => 'ext' ];
	foreach ( $which as $slug => $image ) {
		$want = $state['expect'][ $image ];
		$got  = e2e_tags( (int) $state['pages'][ $slug ] );
		e2e_check( "{$slug}: page served", $got['html'] );
		e2e_check( "{$slug}: og:image with width and height", $want['og'] === $got['og'], wp_json_encode( [ 'want' => $want['og'], 'got' => $got['og'] ] ) );
		e2e_check( "{$slug}: og:image:alt", $want['alt'] === $got['alt'], $got['alt'] );
		e2e_check( "{$slug}: twitter:image from the same source", $want['tw'] === $got['tw'], $got['tw'] );
		e2e_check( "{$slug}: schema #primaryimage", $want['full'] === $got['primary'], wp_json_encode( $got['primary'] ) );
	}
}

/** Under 0.7.37 the pages whose share image is a content URL print no size. */
function e2e_old(): void {
	$state = get_option( E2E_OPTION );
	foreach ( [ 'bare-sized', 'gb-no-id', 'loose-file' ] as $slug ) {
		$got = e2e_tags( (int) $state['pages'][ $slug ] );
		e2e_check( "0.7.37 {$slug}: og:image printed with no size", '' !== $got['og'][0] && 0 === $got['og'][1] && 0 === $got['og'][2], wp_json_encode( $got['og'] ) );
	}
}

function e2e_cleanup(): void {
	$state = get_option( E2E_OPTION );
	foreach ( (array) ( $state['pages'] ?? [] ) as $id ) {
		wp_delete_post( (int) $id, true );
	}
	foreach ( get_posts( [ 'post_type' => 'attachment', 'post_status' => 'any', 's' => 'E2E 738', 'numberposts' => -1, 'fields' => 'ids' ] ) as $id ) {
		wp_delete_attachment( (int) $id, true );
	}
	if ( ! empty( $state['loose'] ) ) {
		@unlink( $state['loose'] );
	}
	delete_option( E2E_OPTION );
	e2e_check( 'cleaned up', false === get_option( E2E_OPTION ) );
}

$phase = $args[0] ?? '';
match ( $phase ) {
	'seed'    => e2e_seed(),
	'check'   => e2e_after(),
	'old'     => e2e_old(),
	'cleanup' => e2e_cleanup(),
	default   => e2e_check( 'phase given (seed, check, old or cleanup)', false, $phase ),
};
echo ( $GLOBALS['e2e_fails'] ?? 0 ) ? "E2E FAILED\n" : "E2E ALL PASS\n";
