<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Migration;

defined( 'ABSPATH' ) || exit;

final class RankMath extends AbstractMetaSource {

	/**
	 * Rank Math variables whose Heirloom name differs. Rank Math's %page% is the
	 * "– Page 2 of 5" text (Heirloom's %pagination%) and its %pagenumber% the
	 * bare number (Heirloom's %page%). The date variables go over in the form
	 * Meta prints for a Yoast import.
	 */
	private const VARS = [
		'sitedesc'     => '%tagline%',
		'page'         => '%pagination%',
		'pagenumber'   => '%page%',
		'name'         => '%author%',
		'term'         => '%term_title%',
		'search_query' => '%search%',
		'currentyear'  => '%%currentyear%%',
		'currentmonth' => '%%currentmonth%%',
		'currentday'   => '%%currentday%%',
		'currentdate'  => '%%currentdate%%',
	];

	/** Variables Meta fills, kept as written when Rank Math uses the same name. */
	private const HEIRLOOM_VARS = [
		'sitename', 'tagline', 'sep', 'title', 'term_title', 'author', 'archive_title',
		'search', 'category', 'page', 'pagination', 'excerpt',
	];

	public function key(): string {
		return 'rankmath';
	}

	public function label(): string {
		return 'Rank Math';
	}

	protected function detectKeys(): array {
		return [
			'rank_math_title',
			'rank_math_description',
			'rank_math_canonical_url',
			'rank_math_robots',
			'rank_math_facebook_image',
		];
	}

	public function mapPost( int $post_id ): array {
		$out = [];

		// Rank Math uses %var% like Heirloom, but not always the same names.
		$title = $this->translateVars( $this->meta( $post_id, 'rank_math_title' ) );
		if ( '' !== $title ) {
			$out['_heirloom_seo_title'] = $title;
		}
		$desc = $this->translateVars( $this->meta( $post_id, 'rank_math_description' ) );
		if ( '' !== $desc ) {
			$out['_heirloom_seo_desc'] = $desc;
		}
		$canonical = $this->meta( $post_id, 'rank_math_canonical_url' );
		if ( '' !== $canonical ) {
			$out['_heirloom_seo_canonical'] = $canonical;
		}
		$robots = get_post_meta( $post_id, 'rank_math_robots', true );
		if ( is_array( $robots ) ) {
			if ( in_array( 'noindex', $robots, true ) ) {
				$out['_heirloom_seo_noindex'] = true;
			}
			if ( in_array( 'nofollow', $robots, true ) ) {
				$out['_heirloom_seo_nofollow'] = true;
			}
		}
		$image = $this->meta( $post_id, 'rank_math_facebook_image_id' );
		if ( '' === $image ) {
			$image = $this->meta( $post_id, 'rank_math_facebook_image' );
		}
		if ( '' !== $image ) {
			$out['_heirloom_seo_og_image'] = $image;
		}
		$schema = $this->mapArticleType( $this->meta( $post_id, 'rank_math_snippet_article_type' ) );
		if ( '' !== $schema ) {
			$out['_heirloom_seo_schema_type'] = $schema;
		}

		return $out;
	}

	/**
	 * A post's own Rank Math title or description in Heirloom's variables
	 * (0.7.33). Any other Rank Math variable (%date%, %focuskw%,
	 * %customfield(name)% …) becomes %%name%%, which Meta removes at print the
	 * way it removes an unfilled Yoast variable; it used to print as written.
	 */
	protected function translateVars( string $value ): string {
		if ( ! str_contains( $value, '%' ) ) {
			return $value;
		}
		return (string) preg_replace_callback(
			'/%([a-z0-9_]+)(\([^()%]*\))?%/i',
			static function ( array $m ): string {
				$name = strtolower( $m[1] );
				if ( '' === ( $m[2] ?? '' ) && isset( self::VARS[ $name ] ) ) {
					return self::VARS[ $name ];
				}
				if ( '' === ( $m[2] ?? '' ) && in_array( $name, self::HEIRLOOM_VARS, true ) ) {
					return '%' . $name . '%';
				}
				return '%%' . $name . '%%';
			},
			$value
		);
	}
}
