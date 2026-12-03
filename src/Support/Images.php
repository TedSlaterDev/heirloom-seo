<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Support;

use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Settings\Options;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the social-share image for a request:
 *   per-post override -> featured image -> first content image -> default -> site icon.
 *
 * The source is resolved once per request (og:image, twitter:image and the
 * schema #primaryimage each ask for it, at different sizes); callers get it at a
 * specific registered size (e.g. the Facebook 1200x630 size for og:image, the X
 * 1600x900 size for twitter:image). Raw-URL sources (overrides, content images,
 * URL defaults) cannot be resized and are returned as-is.
 *
 * A content image is traced to its attachment where it can be (0.7.38), so it
 * gets the share sizes, dimensions and alt text a featured image gets. One that
 * can't be traced but is a file in uploads still gets its size, read from disk:
 * without og:image:width and :height, Facebook shows the first share of a new
 * image with no picture while it processes the image in the background.
 *
 * A source stored as an uploads URL is mapped back to its attachment with
 * attachment_url_to_postid(), an unindexed meta_value scan that costs hundreds of
 * milliseconds on a large postmeta table. The answer is remembered across
 * requests in a transient keyed by the uploads-relative path that core matches
 * against _wp_attached_file, and forgotten whenever an attachment's file path is
 * written or the attachment is deleted (see registerCacheInvalidation()). A
 * remembered attachment is also re-checked on use, so a change made while those
 * hooks weren't running (plugin inactive or rolled back) can't leave it stale.
 */
final class Images {

	/** Transient-name prefix for remembered lookups. uninstall.php matches it. */
	public const CACHE_PREFIX = 'hseo_u2i_';

	private const HIT_TTL    = 30 * DAY_IN_SECONDS;
	private const MISS_TTL   = DAY_IN_SECONDS;
	private const ERROR_TTL  = 5 * MINUTE_IN_SECONDS;
	private const MEMO_LIMIT = 64;

	/** @var array{key:string,source:array{id:int}|array{url:string,width?:int,height?:int,alt?:string}|null}|null */
	private static ?array $sourceMemo = null;

	/** @var array<string,int> Cache key => attachment ID (0 = not an attachment), this request. */
	private static array $idMemo = [];

	/**
	 * @return array{url:string,width:int,height:int,alt:string}|null
	 */
	public static function forContext( Context $context, Options $options, string $size = 'full' ): ?array {
		$source = self::source( $context, $options );
		if ( null === $source ) {
			return null;
		}

		if ( isset( $source['id'] ) ) {
			return self::fromAttachment( $source['id'], $size );
		}

		return [
			'url'    => $source['url'],
			'width'  => $source['width'] ?? 0,
			'height' => $source['height'] ?? 0,
			'alt'    => $source['alt'] ?? '',
		];
	}

	/** Forget what this request has memoized (tests, or a mid-request change to the inputs). */
	public static function flush(): void {
		self::$sourceMemo = null;
		self::$idMemo     = [];
	}

	/**
	 * Keep remembered lookups honest. A lookup's answer can only change when an
	 * attachment's file path (_wp_attached_file) is written or the attachment is
	 * deleted, so forget the path an attachment is leaving (before the write),
	 * the path it takes (after), and everything a deleted attachment answered to.
	 * The post-meta handlers return at once for every other meta key.
	 */
	public static function registerCacheInvalidation(): void {
		add_action( 'add_attachment', [ self::class, 'onAttachmentAdded' ] );
		add_action( 'delete_attachment', [ self::class, 'onAttachmentDeleted' ] );
		add_action( 'update_post_meta', [ self::class, 'onAttachedFileLeaving' ], 10, 3 );
		add_action( 'delete_post_meta', [ self::class, 'onAttachedFileLeaving' ], 10, 3 );
		add_action( 'added_post_meta', [ self::class, 'onAttachedFileArrived' ], 10, 4 );
		add_action( 'updated_post_meta', [ self::class, 'onAttachedFileArrived' ], 10, 4 );
	}

	/**
	 * A new upload can land at a path remembered as "not an attachment".
	 *
	 * @param int|string $attachment_id
	 */
	public static function onAttachmentAdded( $attachment_id ): void {
		$id = (int) $attachment_id;
		self::forget( [ get_post_meta( $id, '_wp_attached_file', true ), self::pathOf( wp_get_attachment_url( $id ) ) ] );
	}

	/**
	 * Fires before the attachment's meta is removed, so everything still resolves.
	 * A big image is served as "-scaled", but its original URL may be cached too.
	 * The file path itself is included because the URLs pass through filters
	 * (a CDN or offload plugin may rewrite them) and the path does not.
	 *
	 * @param int|string $attachment_id
	 */
	public static function onAttachmentDeleted( $attachment_id ): void {
		$id = (int) $attachment_id;
		self::forget(
			[
				get_post_meta( $id, '_wp_attached_file', true ),
				self::pathOf( wp_get_attachment_url( $id ) ),
				self::pathOf( wp_get_original_image_url( $id ) ),
			]
		);
	}

	/**
	 * Before an attachment's file path changes (a big upload re-filed as
	 * "-scaled", an image-editor save or restore, a media-replace plugin) or is
	 * removed: forget the path it is leaving, whose remembered answer is about
	 * to go stale. Runs before the write, while the old value is still readable.
	 *
	 * @param int|int[]  $meta_id   Unused.
	 * @param int|string $object_id Post ID.
	 * @param string     $meta_key  Meta key being written.
	 */
	public static function onAttachedFileLeaving( $meta_id, $object_id, $meta_key ): void {
		if ( '_wp_attached_file' === $meta_key ) {
			self::forget( [ get_post_meta( (int) $object_id, '_wp_attached_file', true ) ] );
		}
	}

	/**
	 * After the write: forget the path the attachment now has, which may have
	 * been remembered as "not an attachment".
	 *
	 * @param int        $meta_id    Unused.
	 * @param int|string $object_id  Unused.
	 * @param string     $meta_key   Meta key written.
	 * @param mixed      $meta_value The file path written.
	 */
	public static function onAttachedFileArrived( $meta_id, $object_id, $meta_key, $meta_value ): void {
		if ( '_wp_attached_file' === $meta_key ) {
			self::forget( [ $meta_value ] );
		}
	}

	/**
	 * The underlying image source, memoized for the request. The key covers every
	 * input read from the arguments: the post and the default-image setting.
	 *
	 * @return array{id:int}|array{url:string,width?:int,height?:int,alt?:string}|null
	 */
	private static function source( Context $context, Options $options ): ?array {
		$post          = $context->post();
		$default_image = $options->get( 'social.default_image' );
		$key           = ( $post ? $post->ID : 0 ) . '|' . ( is_scalar( $default_image ) ? (string) $default_image : '' );

		if ( null === self::$sourceMemo || self::$sourceMemo['key'] !== $key ) {
			self::$sourceMemo = [
				'key'    => $key,
				'source' => self::resolveSource( $post, $default_image ),
			];
		}
		return self::$sourceMemo['source'];
	}

	/**
	 * @return array{id:int}|array{url:string,width?:int,height?:int,alt?:string}|null
	 */
	private static function resolveSource( ?WP_Post $post, mixed $default_image ): ?array {
		if ( $post ) {
			$override = get_post_meta( $post->ID, '_heirloom_seo_og_image', true );
			if ( is_numeric( $override ) ) {
				// An ID, used only if it still names an image; "0" is no override, not a URL.
				if ( self::isImage( (int) $override ) ) {
					return [ 'id' => (int) $override ];
				}
			} elseif ( is_string( $override ) && '' !== $override ) {
				$by_url = self::urlToId( $override );
				return $by_url ? [ 'id' => $by_url ] : [ 'url' => esc_url_raw( $override ) ];
			}

			$thumb_id = (int) get_post_thumbnail_id( $post );
			if ( self::isImage( $thumb_id ) ) {
				return [ 'id' => $thumb_id ];
			}

			$content_image = self::contentSource( (string) $post->post_content );
			if ( null !== $content_image ) {
				return $content_image;
			}
		}

		if ( is_numeric( $default_image ) ) {
			if ( self::isImage( (int) $default_image ) ) {
				return [ 'id' => (int) $default_image ];
			}
		} elseif ( is_string( $default_image ) && '' !== $default_image ) {
			$by_url = self::urlToId( $default_image );
			return $by_url ? [ 'id' => $by_url ] : [ 'url' => esc_url_raw( $default_image ) ];
		}

		$icon_id = (int) get_option( 'site_icon' );
		if ( $icon_id ) {
			return [ 'id' => $icon_id ];
		}

		return null;
	}

	/**
	 * Whether a stored image ID still gives an image to share (0.7.40): the same
	 * call fromAttachment() makes for the full size, so an ID that passes always
	 * prints. A featured image, override or default whose attachment was deleted,
	 * or an ID that names some other post, would print no og:image at all and
	 * stop the fallbacks after it; it is passed over instead.
	 */
	private static function isImage( int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		$src = wp_get_attachment_image_src( $id, 'full' );
		return is_array( $src ) && ! empty( $src[0] );
	}

	/**
	 * Recover an attachment ID from a local uploads URL, so a media-library
	 * selection stored as a URL still resizes to the registered share sizes.
	 * Returns 0 for external URLs (left as-is), before touching any cache.
	 *
	 * Remembered per request, then in a transient. A remembered ID is looked up
	 * afresh unless it still names an attachment filed at the path it had when
	 * remembered; both reads are ones the renderer makes for it anyway.
	 */
	private static function urlToId( string $url ): int {
		$uploads = wp_get_upload_dir();
		if ( '' === $url || empty( $uploads['baseurl'] ) || ! str_contains( $url, (string) $uploads['baseurl'] ) ) {
			return 0;
		}

		$key = self::cacheKey( self::lookupPath( $url, (string) $uploads['baseurl'] ) );
		if ( isset( self::$idMemo[ $key ] ) ) {
			return self::$idMemo[ $key ];
		}

		$cached = get_transient( $key );
		$id     = is_array( $cached ) && isset( $cached['id'] ) ? (int) $cached['id'] : null;
		if ( null !== $id && $id > 0 && ! self::stillFiled( $id, $cached['file'] ?? null ) ) {
			$id = null; // Deleted or re-filed behind our back: look it up again; set_transient() replaces the entry.
		}

		if ( null === $id ) {
			$id = self::lookUp( $url, $key );
		}

		if ( count( self::$idMemo ) >= self::MEMO_LIMIT ) {
			self::$idMemo = []; // Bounded for long-running WP-CLI loops.
		}
		self::$idMemo[ $key ] = $id;

		return $id;
	}

	/**
	 * Run the slow lookup once and remember the answer: a hit for 30 days, a miss
	 * for a day. Core's lookup reads postmeta only, so it can name a post that is
	 * not an attachment (an orphaned or stray _wp_attached_file row); that is
	 * remembered as a miss, or it would be looked up again on every request. A
	 * miss caused by a failed query is remembered for minutes, not a day. A hit
	 * records the attachment's file path for stillFiled().
	 */
	private static function lookUp( string $url, string $key ): int {
		global $wpdb;

		$id     = (int) attachment_url_to_postid( $url );
		$failed = 0 === $id && isset( $wpdb->last_error ) && '' !== $wpdb->last_error;
		if ( $id > 0 && ! self::isAttachment( $id ) ) {
			$id = 0;
		}

		if ( $id > 0 ) {
			$entry = [
				'id'   => $id,
				'file' => get_post_meta( $id, '_wp_attached_file', true ),
			];
			$ttl   = self::HIT_TTL;
		} else {
			$entry = [ 'id' => 0 ];
			$ttl   = $failed ? self::ERROR_TTL : self::MISS_TTL;
		}
		set_transient( $key, $entry, $ttl );

		return $id;
	}

	/**
	 * A remembered hit stands while the attachment exists and is still filed at
	 * the path it had when remembered. An image-editor save, a "-scaled" re-file
	 * or a media-replace plugin moves it, after which core no longer maps the old
	 * URL to it.
	 */
	private static function stillFiled( int $id, mixed $file ): bool {
		return self::isAttachment( $id ) && get_post_meta( $id, '_wp_attached_file', true ) === $file;
	}

	/**
	 * What attachment_url_to_postid() compares with _wp_attached_file: the URL with
	 * the uploads base stripped. A URL that doesn't start with the base (core never
	 * maps it to an attachment) is keyed as given, so URL forms that core answers
	 * differently never share an entry.
	 */
	private static function lookupPath( string $url, string $baseurl ): string {
		$prefix = $baseurl . '/';
		return ( '' !== $baseurl && str_starts_with( $url, $prefix ) ) ? substr( $url, strlen( $prefix ) ) : $url;
	}

	/**
	 * The lookup path for a URL from WordPress (false or empty when there is none).
	 *
	 * @param mixed $url
	 */
	private static function pathOf( $url ): ?string {
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}
		$uploads = wp_get_upload_dir();
		return self::lookupPath( $url, empty( $uploads['baseurl'] ) ? '' : (string) $uploads['baseurl'] );
	}

	private static function cacheKey( string $path ): string {
		return self::CACHE_PREFIX . md5( $path );
	}

	private static function isAttachment( int $id ): bool {
		$post = get_post( $id );
		return $post instanceof WP_Post && 'attachment' === $post->post_type;
	}

	/**
	 * @param array<int,mixed> $paths Lookup paths; anything that isn't a non-empty string is skipped.
	 */
	private static function forget( array $paths ): void {
		$keys = [];
		foreach ( $paths as $path ) {
			if ( is_string( $path ) && '' !== $path ) {
				$keys[ self::cacheKey( $path ) ] = true;
			}
		}
		foreach ( array_keys( $keys ) as $key ) {
			delete_transient( $key );
		}
		self::flush();
	}

	/**
	 * @return array{url:string,width:int,height:int,alt:string}|null
	 */
	private static function fromAttachment( int $id, string $size ): ?array {
		$src = wp_get_attachment_image_src( $id, $size );
		if ( ! $src || empty( $src[0] ) ) {
			// Nothing at that size (a filter said no): fall back to full.
			$src = wp_get_attachment_image_src( $id, 'full' );
		} elseif ( 'full' !== $size && empty( $src[3] ) ) {
			// No file at that size (uploaded before the size existed, or not made for
			// it): core hands back the full file with its width and height shrunk to
			// fit the size's box (image_constrain_size_for_editor()), so a 1000x667
			// file is announced as 945x630 (0.7.39). Take the full file's own numbers
			// when that is the file served; a filter serving a resized copy (another
			// URL, as a CDN does) is left as it answered.
			$full = wp_get_attachment_image_src( $id, 'full' );
			if ( is_array( $full ) && ( $full[0] ?? '' ) === $src[0] ) {
				$src = $full;
			}
		}
		if ( ! $src || empty( $src[0] ) ) {
			return null;
		}

		$alt = get_post_meta( $id, '_wp_attachment_image_alt', true );

		return [
			'url'    => (string) $src[0],
			'width'  => (int) ( $src[1] ?? 0 ),
			'height' => (int) ( $src[2] ?? 0 ),
			'alt'    => is_string( $alt ) ? $alt : '',
		];
	}

	/**
	 * The share source for the first image in the content (0.7.38), in order:
	 *   1. the attachment ID the editor wrote into the markup, when that
	 *      attachment really has this file (no database scan);
	 *   2. the attachment a local uploads URL is filed under, or whose generated
	 *      size it is, through urlToId()'s remembered lookups. On a cold cache a
	 *      generated size costs up to three lookups: as written, then the image
	 *      it was made from, then that image's "-scaled" copy;
	 *   3. the URL as written, with the tag's alt text and, for a file in
	 *      uploads, its size read from disk. External URLs stay as they were.
	 *
	 * @return array{id:int}|array{url:string,width?:int,height?:int,alt?:string}|null
	 */
	private static function contentSource( string $content ): ?array {
		$img = self::firstImage( $content );
		if ( null === $img ) {
			return null;
		}
		$src = esc_url_raw( $img['src'] );
		if ( '' === $src ) {
			return null;
		}

		$id = self::markupId( $content, $img );
		if ( $id > 0 && self::hasFile( $id, $src ) ) {
			return [ 'id' => $id ];
		}

		foreach ( self::attachmentUrls( $src ) as $i => $url ) {
			$id = self::urlToId( $url );
			if ( $id > 0 && ( 0 === $i || self::hasFile( $id, $src ) ) ) {
				return [ 'id' => $id ];
			}
		}

		return [
			'url' => $src,
			'alt' => $img['alt'],
		] + self::sizeOnDisk( $src );
	}

	/**
	 * The first <img> in the content that has a src: its src, alt and class
	 * (entities decoded), and where the tag starts. "data-src" and "srcset" are
	 * not "src".
	 *
	 * @return array{src:string,alt:string,class:string,at:int}|null
	 */
	private static function firstImage( string $content ): ?array {
		if ( false === stripos( $content, '<img' ) ) {
			return null;
		}
		$from = 0;
		while ( preg_match( '/<img\b[^>]*>/i', $content, $match, PREG_OFFSET_CAPTURE, $from ) ) {
			[ $tag, $at ] = $match[0];
			$attr         = static fn( string $name ): string => preg_match( '/(?<![\w-])' . $name . '\s*=\s*(["\'])(.*?)\1/is', $tag, $value )
				? html_entity_decode( $value[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' )
				: '';
			$src          = trim( $attr( 'src' ) );
			if ( '' !== $src ) {
				return [
					'src'   => $src,
					'alt'   => trim( $attr( 'alt' ) ),
					'class' => $attr( 'class' ),
					'at'    => (int) $at,
				];
			}
			$from = (int) $at + strlen( $tag );
		}
		return null;
	}

	/**
	 * The attachment ID the editor recorded for the image: core's "wp-image-N"
	 * class (image, cover, gallery, media & text and classic-editor images), or
	 * else the mediaId of the GenerateBlocks image block the tag belongs to,
	 * which is the last block opened before it. 0 when there is neither.
	 *
	 * @param array{class:string,at:int} $img
	 */
	private static function markupId( string $content, array $img ): int {
		if ( preg_match( '/(?:^|\s)wp-image-(\d+)(?=\s|$)/', $img['class'], $match ) ) {
			return (int) $match[1];
		}
		$before = substr( $content, 0, $img['at'] );
		$opened = strrpos( $before, '<!-- wp:' );
		if ( false === $opened ) {
			return 0;
		}
		$comment = substr( $before, $opened );
		$end     = strpos( $comment, '-->' );
		$comment = false === $end ? $comment : substr( $comment, 0, $end );
		return preg_match( '#^<!-- wp:generateblocks/(?:media|image)\s.*?"mediaId":"?(\d+)#s', $comment, $match ) ? (int) $match[1] : 0;
	}

	/**
	 * Whether the attachment is an image with a file of this URL's name: its
	 * own file, its pre-"-scaled" original or one of its generated sizes. Guards
	 * against an ID the markup kept after the src changed, or one copied from
	 * another site, and against a guessed original that isn't this image's.
	 */
	private static function hasFile( int $id, string $url ): bool {
		$name = self::fileName( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( '' === $name || ! wp_attachment_is_image( $id ) ) {
			return false;
		}
		$files = [ get_post_meta( $id, '_wp_attached_file', true ) ];
		$meta  = wp_get_attachment_metadata( $id );
		if ( is_array( $meta ) ) {
			$files[] = $meta['file'] ?? '';
			$files[] = $meta['original_image'] ?? '';
			foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : [] as $size ) {
				$files[] = is_array( $size ) ? ( $size['file'] ?? '' ) : '';
			}
		}
		foreach ( $files as $file ) {
			if ( is_string( $file ) && '' !== $file && self::fileName( $file ) === $name ) {
				return true;
			}
		}
		return false;
	}

	/** The last path segment, decoded: "2026/09/photo-1024x683.jpg" gives "photo-1024x683.jpg". */
	private static function fileName( string $path ): string {
		$path = rawurldecode( $path );
		$cut  = strrpos( $path, '/' );
		return false === $cut ? $path : substr( $path, $cut + 1 );
	}

	/**
	 * The URLs a local uploads image may be filed under: as written (without a
	 * query string, which core's lookup never matches), then for a generated
	 * size ("photo-1024x683.jpg") the image it was made from ("photo.jpg", or
	 * "photo-scaled.jpg" for a big upload). None for an external URL.
	 *
	 * @return string[]
	 */
	private static function attachmentUrls( string $src ): array {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) || ! str_contains( $src, (string) $uploads['baseurl'] ) ) {
			return [];
		}
		$bare = substr( $src, 0, strcspn( $src, '?#' ) );
		$urls = [ $bare ];
		if ( preg_match( '/^(.+)-\d+x\d+(\.[a-z0-9]+)$/i', $bare, $match ) ) {
			$urls[] = $match[1] . $match[2];
			$urls[] = $match[1] . '-scaled' . $match[2];
		}
		return $urls;
	}

	/**
	 * Width and height of an image in the uploads folder, read from the file's
	 * header. Nothing for an external URL, a path that climbs out of uploads, or
	 * a file that isn't on this server (an offload plugin may have moved it).
	 *
	 * @return array{width?:int,height?:int}
	 */
	private static function sizeOnDisk( string $src ): array {
		$uploads = wp_get_upload_dir();
		$base    = preg_replace( '#^https?:#i', '', (string) ( $uploads['baseurl'] ?? '' ) ) . '/';
		$dir     = (string) ( $uploads['basedir'] ?? '' );
		$url     = (string) preg_replace( '#^https?:#i', '', substr( $src, 0, strcspn( $src, '?#' ) ) );
		if ( '/' === $base || '' === $dir || ! str_starts_with( $url, $base ) ) {
			return [];
		}
		$relative = rawurldecode( substr( $url, strlen( $base ) ) );
		if ( '' === $relative || str_contains( $relative, "\0" ) || in_array( '..', preg_split( '#[/\\\\]#', $relative ), true ) ) {
			return [];
		}
		$file = $dir . '/' . $relative;
		$size = is_file( $file ) ? wp_getimagesize( $file ) : false;
		if ( ! is_array( $size ) || (int) ( $size[0] ?? 0 ) < 1 || (int) ( $size[1] ?? 0 ) < 1 ) {
			return [];
		}
		return [
			'width'  => (int) $size[0],
			'height' => (int) $size[1],
		];
	}
}
