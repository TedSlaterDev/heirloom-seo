<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Support;

use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * A post's primary category (0.7.32): the one picked in the Heirloom SEO box,
 * or carried over from Yoast SEO's primary category by the Yoast import, while
 * the post is still in it; otherwise its first category, as before.
 *
 * Yoast uses its primary category for breadcrumbs, %%primary_category%% and,
 * with %category% in the permalink structure, the post's URL. Without it a
 * post filed under several categories changed its breadcrumb trail, its
 * article section and, on such a site, its URL after a switch.
 */
final class PrimaryCategory {

	public const META = '_heirloom_seo_primary_category';

	/** The post's primary category, or null when it has none. */
	public static function of( WP_Post $post ): ?WP_Term {
		$terms = get_the_terms( $post, 'category' );
		if ( ! is_array( $terms ) || ! $terms ) {
			return null;
		}
		return self::pick( $post->ID, $terms ) ?? ( $terms[0] instanceof WP_Term ? $terms[0] : null );
	}

	public static function name( WP_Post $post ): string {
		$term = self::of( $post );
		return $term ? $term->name : '';
	}

	/**
	 * Hooked to post_link_category, which core applies only with %category% in
	 * the permalink structure: the post's URL uses its primary category, as it
	 * did under Yoast. Without a pick, core's choice (the lowest term ID) stands.
	 *
	 * @param mixed $category   Core's choice.
	 * @param mixed $categories The post's categories.
	 * @param mixed $post       The post.
	 * @return mixed
	 */
	public static function linkCategory( $category, $categories = null, $post = null ) {
		if ( ! $post instanceof WP_Post || ! is_array( $categories ) ) {
			return $category;
		}
		return self::pick( $post->ID, $categories ) ?? $category;
	}

	/**
	 * The picked category, when the post is in it.
	 *
	 * @param array<int,mixed> $terms The post's categories.
	 */
	private static function pick( int $post_id, array $terms ): ?WP_Term {
		$picked = (int) get_post_meta( $post_id, self::META, true );
		if ( $picked < 1 ) {
			return null;
		}
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term && (int) $term->term_id === $picked ) {
				return $term;
			}
		}
		return null;
	}
}
