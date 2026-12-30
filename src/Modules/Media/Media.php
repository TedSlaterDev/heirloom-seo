<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Modules\Media;

use OrchardGrove\HeirloomSeo\ModuleInterface;
use OrchardGrove\HeirloomSeo\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Social share image sizing.
 *
 * Resolves which registered image size to use for og:image and twitter:image,
 * preferring (in order): an explicit setting -> an existing `facebook`/`twitter`
 * size (e.g. registered in a theme's functions.php) -> the plugin's own
 * `heirloom_og` (1200x630) / `heirloom_twitter` (1600x900) -> `full`.
 *
 * Optionally registers those managed sizes when nothing suitable exists, and
 * crop-upscales undersized originals so the share sizes always hit their exact
 * dimensions — scoped to the share sizes only.
 */
final class Media implements ModuleInterface {

	public const OG_SIZE      = 'heirloom_og';
	public const TWITTER_SIZE = 'heirloom_twitter';

	private const OG_DIMS      = [ 1200, 630 ];
	private const TWITTER_DIMS = [ 1600, 900 ];

	/** @var array<int,array{0:int,1:int}>|null */
	private ?array $dimsMemo = null;

	public function __construct( private Options $options ) {}

	public function register(): void {
		add_action( 'after_setup_theme', [ $this, 'registerSizes' ], 99 );

		if ( $this->options->bool( 'social.upscale_crops' ) ) {
			add_filter( 'image_resize_dimensions', [ $this, 'upscaleCrop' ], 10, 6 );
		}
		if ( $this->options->bool( 'media.fill_alt' ) ) {
			add_filter( 'wp_content_img_tag', [ $this, 'fillAlt' ], 10, 3 );
		}
	}

	/**
	 * A picture in a post keeps the alt text it had when it was added, usually
	 * none, whatever the Media Library says later. Where it has none, print the
	 * library's (0.7.46). Core has nearly always loaded the picture's meta by
	 * now, for its size and srcset, so this adds no query.
	 *
	 * @param mixed $tag           The full <img> tag.
	 * @param mixed $context       Unused.
	 * @param mixed $attachment_id 0 for a picture that isn't in the library.
	 */
	public function fillAlt( $tag, $context = '', $attachment_id = 0 ): string {
		$tag = (string) $tag;
		if ( (int) $attachment_id <= 0
			|| preg_match( '~\salt\s*=\s*(?:"\s*[^"\s]|\'\s*[^\'\s]|[^\s"\'>])~i', $tag )
			|| preg_match( '~\s(?:role\s*=\s*["\']?(?:presentation|none)|aria-hidden\s*=\s*["\']?true)~i', $tag ) ) {
			return $tag; // Has its own, or is marked as decoration.
		}
		$alt = trim( wp_strip_all_tags( (string) get_post_meta( (int) $attachment_id, '_wp_attachment_image_alt', true ) ) );
		if ( '' === $alt ) {
			return $tag;
		}
		$tag = (string) preg_replace( '~\salt(?:\s*=\s*(?:"\s*"|\'\s*\'))?(?=[\s/>])~i', '', $tag );
		// Not at a fixed place: another plugin may have wrapped it in <picture> by now.
		$at = stripos( $tag, '<img' );
		return false === $at ? $tag : substr_replace( $tag, ' alt="' . esc_attr( $alt ) . '"', $at + 4, 0 );
	}

	public function registerSizes(): void {
		add_theme_support( 'post-thumbnails' );

		if ( ! $this->options->bool( 'social.generate_sizes' ) ) {
			return;
		}

		if (
			'auto' === $this->options->str( 'social.og_image_size', 'auto' )
			&& ! has_image_size( 'facebook' )
			&& ! has_image_size( self::OG_SIZE )
		) {
			add_image_size( self::OG_SIZE, self::OG_DIMS[0], self::OG_DIMS[1], true );
		}

		if (
			'auto' === $this->options->str( 'social.twitter_image_size', 'auto' )
			&& ! has_image_size( 'twitter' )
			&& ! has_image_size( self::TWITTER_SIZE )
		) {
			add_image_size( self::TWITTER_SIZE, self::TWITTER_DIMS[0], self::TWITTER_DIMS[1], true );
		}
	}

	/** The image size name to request for og:image. */
	public static function ogSize( Options $options ): string {
		$configured = $options->str( 'social.og_image_size', 'auto' );
		if ( 'auto' !== $configured && '' !== $configured && has_image_size( $configured ) ) {
			return $configured;
		}
		if ( has_image_size( 'facebook' ) ) {
			return 'facebook';
		}
		if ( has_image_size( self::OG_SIZE ) ) {
			return self::OG_SIZE;
		}
		return 'full';
	}

	/** The image size name to request for twitter:image. */
	public static function twitterSize( Options $options ): string {
		$configured = $options->str( 'social.twitter_image_size', 'auto' );
		if ( 'auto' !== $configured && '' !== $configured && has_image_size( $configured ) ) {
			return $configured;
		}
		if ( has_image_size( 'twitter' ) ) {
			return 'twitter';
		}
		if ( has_image_size( self::TWITTER_SIZE ) ) {
			return self::TWITTER_SIZE;
		}
		return 'full';
	}

	/**
	 * Crop-upscale undersized originals to the exact managed share dimensions.
	 *
	 * @param mixed     $default Passed through unchanged unless we override.
	 * @param int|false $orig_w
	 * @param int|false $orig_h
	 * @param int|false $dest_w
	 * @param int|false $dest_h
	 * @param bool      $crop
	 * @return mixed null/array per the image_resize_dimensions contract.
	 */
	public function upscaleCrop( $default, $orig_w, $orig_h, $dest_w, $dest_h, $crop ) {
		if ( ! $crop || ! $orig_w || ! $orig_h || ! $dest_w || ! $dest_h ) {
			return $default;
		}
		if ( ! $this->isManagedDim( (int) $dest_w, (int) $dest_h ) ) {
			return $default;
		}
		// Source already big enough — let WordPress crop normally (no upscale).
		if ( $orig_w >= $dest_w && $orig_h >= $dest_h ) {
			return $default;
		}

		$ratio  = max( $dest_w / $orig_w, $dest_h / $orig_h );
		$crop_w = (int) round( $dest_w / $ratio );
		$crop_h = (int) round( $dest_h / $ratio );
		$src_x  = (int) floor( ( $orig_w - $crop_w ) / 2 );
		$src_y  = (int) floor( ( $orig_h - $crop_h ) / 2 );

		return [ 0, 0, $src_x, $src_y, (int) $dest_w, (int) $dest_h, $crop_w, $crop_h ];
	}

	private function isManagedDim( int $width, int $height ): bool {
		foreach ( $this->managedDims() as [ $w, $h ] ) {
			if ( $w === $width && $h === $height ) {
				return true;
			}
		}
		return false;
	}

	/** @return array<int,array{0:int,1:int}> */
	private function managedDims(): array {
		if ( null !== $this->dimsMemo ) {
			return $this->dimsMemo;
		}

		$dims  = [];
		$sizes = wp_get_registered_image_subsizes();
		foreach ( [ self::ogSize( $this->options ), self::twitterSize( $this->options ) ] as $name ) {
			if ( 'full' === $name ) {
				continue;
			}
			if ( isset( $sizes[ $name ]['width'], $sizes[ $name ]['height'] ) ) {
				$dims[] = [ (int) $sizes[ $name ]['width'], (int) $sizes[ $name ]['height'] ];
			}
		}

		return $this->dimsMemo = $dims;
	}
}
