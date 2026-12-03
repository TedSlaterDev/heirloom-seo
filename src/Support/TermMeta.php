<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Support;

use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * A category's or tag's own SEO description and noindex flag (0.7.34): term
 * meta, set on the term's edit screen (Admin\TermFields) or by the Yoast
 * import. Registered on every request, as PostMeta is, so every write runs
 * the sanitizer; not in the REST API.
 *
 * The noindex flag is stored only when set (deleted when cleared), so the
 * sitemap can leave flagged terms out with a NOT EXISTS join. A write of a
 * false value from elsewhere (`wp term meta update <id> _heirloom_seo_noindex 0`,
 * another plugin) deletes the row too (dropCleared()): an empty row would keep
 * the term out of the sitemap while its page said index.
 */
final class TermMeta {

	public const DESC    = '_heirloom_seo_desc';
	public const NOINDEX = '_heirloom_seo_noindex';

	public static function register(): void {
		$auth = static fn( $allowed, $meta_key, $object_id ) => current_user_can( 'edit_term', (int) $object_id );
		register_term_meta(
			'',
			self::DESC,
			[
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'auth_callback'     => $auth,
				// Keeps %variables%, and an emoji on a utf8mb3 site (Text::storable()).
				'sanitize_callback' => static fn( $value ) => Text::storable( Text::template( (string) $value ), 'term' ),
			]
		);
		register_term_meta(
			'',
			self::NOINDEX,
			[
				'type'              => 'boolean',
				'single'            => true,
				'show_in_rest'      => false,
				'auth_callback'     => $auth,
				'sanitize_callback' => [ self::class, 'flag' ],
			]
		);
		add_action( 'added_term_meta', [ self::class, 'dropCleared' ], 10, 4 );
		add_action( 'updated_term_meta', [ self::class, 'dropCleared' ], 10, 4 );
	}

	/**
	 * A noindex value as a boolean: "0", "false", "no", "off" and "" are false
	 * (a bare (bool) cast reads "false" as true).
	 */
	public static function flag( mixed $value ): bool {
		return is_scalar( $value ) ? (bool) filter_var( $value, FILTER_VALIDATE_BOOLEAN ) : ! empty( $value );
	}

	/**
	 * After a noindex row was written: a cleared flag leaves no row.
	 *
	 * @param int    $meta_id   Unused.
	 * @param int    $term_id   The term.
	 * @param string $meta_key  The key written.
	 * @param mixed  $value     The value as sanitized.
	 */
	public static function dropCleared( $meta_id, $term_id, $meta_key, $value ): void {
		if ( self::NOINDEX === $meta_key && ! self::flag( $value ) ) {
			delete_term_meta( (int) $term_id, self::NOINDEX );
		}
	}

	/** The term's own description, '' when it has none. */
	public static function description( WP_Term $term ): string {
		$value = get_term_meta( $term->term_id, self::DESC, true );
		return is_string( $value ) ? trim( $value ) : '';
	}

	public static function isNoindex( WP_Term $term ): bool {
		return self::flag( get_term_meta( $term->term_id, self::NOINDEX, true ) );
	}

	/**
	 * Set or clear the flag: a set flag is the stored '1', a cleared one has
	 * no row.
	 */
	public static function setNoindex( int $term_id, bool $noindex ): bool {
		if ( ! $noindex ) {
			delete_term_meta( $term_id, self::NOINDEX );
			return true;
		}
		return false !== update_term_meta( $term_id, self::NOINDEX, 1 ) || (bool) get_term_meta( $term_id, self::NOINDEX, true );
	}

	/**
	 * Taxonomies whose terms get the fields: public ones with an admin screen
	 * and archive pages (those the sitemaps and the title templates cover).
	 *
	 * @return string[]
	 */
	public static function taxonomies(): array {
		$out = [];
		foreach ( get_taxonomies( [ 'public' => true, 'show_ui' => true ], 'objects' ) as $name => $taxonomy ) {
			if ( ! empty( $taxonomy->publicly_queryable ) && 'post_format' !== $name ) {
				$out[] = (string) $name;
			}
		}
		return $out;
	}
}
