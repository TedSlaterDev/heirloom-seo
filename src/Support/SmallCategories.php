<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Support;

use OrchardGrove\HeirloomSeo\Settings\Options;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Robots tab → "Small categories" (0.7.46): a category with fewer than N posts
 * asks not to be indexed and leaves the sitemap, until it has N. Off at 0. A
 * category with subcategories is left alone: its page lists their posts too,
 * and its own count says nothing about them.
 */
final class SmallCategories {

	/** N, or 0 while the option is off. */
	public static function minimum( Options $options ): int {
		return max( 0, $options->int( 'robots.small_categories', 0 ) );
	}

	/** For the archive being viewed. Subcategories come from core's own cached list, so this runs no query. */
	public static function isSmall( WP_Term $term, int $minimum ): bool {
		return $minimum > 0
			&& 'category' === $term->taxonomy
			&& (int) $term->count < $minimum
			&& [] === (array) get_term_children( (int) $term->term_id, 'category' );
	}

	/**
	 * Every small category, for the sitemap build and the Robots tab's count.
	 *
	 * @return int[]
	 */
	public static function ids( int $minimum ): array {
		if ( $minimum < 1 ) {
			return [];
		}
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a sitemap build or an admin screen; term_taxonomy is small.
			$wpdb->prepare(
				"SELECT tt.term_id FROM {$wpdb->term_taxonomy} tt
				LEFT JOIN {$wpdb->term_taxonomy} child ON child.parent = tt.term_id AND child.taxonomy = 'category'
				WHERE tt.taxonomy = 'category' AND tt.count < %d AND child.term_id IS NULL
				ORDER BY tt.term_id",
				$minimum
			)
		);
		return array_map( 'intval', (array) $ids );
	}
}
