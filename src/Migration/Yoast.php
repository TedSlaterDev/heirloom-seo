<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Migration;

use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\PrimaryCategory;
use OrchardGrove\HeirloomSeo\Support\TermMeta;
use OrchardGrove\HeirloomSeo\Support\Text;

defined( 'ABSPATH' ) || exit;

final class Yoast extends AbstractMetaSource {

	public function key(): string {
		return 'yoast';
	}

	public function label(): string {
		return 'Yoast SEO';
	}

	protected function detectKeys(): array {
		return [
			'_yoast_wpseo_title',
			'_yoast_wpseo_metadesc',
			'_yoast_wpseo_canonical',
			'_yoast_wpseo_meta-robots-noindex',
			'_yoast_wpseo_opengraph-image',
			'_yoast_wpseo_primary_category',
		];
	}

	public function mapPost( int $post_id ): array {
		$out = [];

		$title = $this->translateVars( $this->meta( $post_id, '_yoast_wpseo_title' ) );
		if ( '' !== $title ) {
			$out['_heirloom_seo_title'] = $title;
		}
		$desc = $this->translateVars( $this->meta( $post_id, '_yoast_wpseo_metadesc' ) );
		if ( '' !== $desc ) {
			$out['_heirloom_seo_desc'] = $desc;
		}
		$canonical = $this->meta( $post_id, '_yoast_wpseo_canonical' );
		if ( '' !== $canonical ) {
			$out['_heirloom_seo_canonical'] = $canonical;
		}
		// Yoast: 0 = post-type default, 1 = noindex, 2 = index (class-wpseo-meta.php, get_robots_noindex()).
		if ( '1' === $this->meta( $post_id, '_yoast_wpseo_meta-robots-noindex' ) ) {
			$out['_heirloom_seo_noindex'] = true;
		}
		if ( '1' === $this->meta( $post_id, '_yoast_wpseo_meta-robots-nofollow' ) ) {
			$out['_heirloom_seo_nofollow'] = true;
		}
		$image = $this->meta( $post_id, '_yoast_wpseo_opengraph-image-id' );
		if ( '' === $image ) {
			$image = $this->meta( $post_id, '_yoast_wpseo_opengraph-image' );
		}
		if ( '' !== $image ) {
			$out['_heirloom_seo_og_image'] = $image;
		}
		$schema = $this->mapArticleType( $this->meta( $post_id, '_yoast_wpseo_schema_article_type' ) );
		if ( '' !== $schema ) {
			$out['_heirloom_seo_schema_type'] = $schema;
		}
		// Yoast's primary category, while the post is still in it (Yoast ignores
		// one it isn't in): breadcrumbs, %category%, the article section and,
		// with %category% in the permalinks, the URL stay as they were.
		$primary = (int) $this->meta( $post_id, '_yoast_wpseo_primary_category' );
		// is_object_in_term(), not has_term(): has_term() loads the whole post
		// (content included) into the cache, for every post an import walks.
		if ( $primary > 0 && true === is_object_in_term( $post_id, 'category', $primary ) ) {
			$out[ PrimaryCategory::META ] = (string) $primary;
		}

		return $out;
	}

	/**
	 * Categories' and tags' own Yoast SEO description and noindex, as Heirloom
	 * term meta (0.7.34). Yoast keeps them in one option, `wpseo_taxonomy_meta`:
	 * taxonomy => term ID => fields. Skip-existing unless $overwrite, as the
	 * post import. Yoast's "index" (index this term even where its taxonomy is
	 * noindex) has no Heirloom setting and is left out; so is a term's own SEO
	 * title (Heirloom titles every archive from the Category / tag format).
	 *
	 * @return int Terms written (would be, on a dry run).
	 */
	public static function importTerms( bool $overwrite, bool $dry_run ): int {
		$all = get_option( 'wpseo_taxonomy_meta' );
		if ( ! is_array( $all ) ) {
			return 0;
		}
		$taxonomies = TermMeta::taxonomies();
		$vars       = self::TITLE_VARS;
		$count      = 0;

		foreach ( $all as $taxonomy => $rows ) {
			if ( ! is_array( $rows ) || ! in_array( (string) $taxonomy, $taxonomies, true ) ) {
				continue;
			}
			foreach ( array_chunk( array_filter( array_map( 'intval', array_keys( $rows ) ) ), 500 ) as $ids ) {
				// One query for the chunk's terms and their meta. A term Yoast kept
				// a row for after it was deleted isn't found and is skipped.
				$terms = get_terms(
					[
						'taxonomy'               => (string) $taxonomy,
						'include'                => $ids,
						'hide_empty'             => false,
						'update_term_meta_cache' => true,
					]
				);
				foreach ( is_array( $terms ) ? $terms : [] as $term ) {
					$fields = $rows[ $term->term_id ] ?? null;
					if ( ! is_array( $fields ) ) {
						continue;
					}
					$touched = false;

					$desc = is_string( $fields['wpseo_desc'] ?? null ) ? Text::template( strtr( $fields['wpseo_desc'], $vars ) ) : '';
					if ( '' !== $desc && ( $overwrite || '' === TermMeta::description( $term ) ) && $desc !== TermMeta::description( $term ) ) {
						$touched = $dry_run || false !== update_term_meta( $term->term_id, TermMeta::DESC, $desc );
					}
					if ( 'noindex' === ( $fields['wpseo_noindex'] ?? '' ) && ! TermMeta::isNoindex( $term ) ) {
						$touched = ( $dry_run || TermMeta::setNoindex( $term->term_id, true ) ) || $touched;
					}
					if ( $touched ) {
						++$count;
					}
				}
			}
		}
		return $count;
	}

	/**
	 * Yoast's site verification codes Heirloom has a setting for: Heirloom's
	 * `verification.*` key => [ Yoast option, field ].
	 */
	private const VERIFICATION = [
		'google'    => [ 'wpseo', 'googleverify' ],
		'bing'      => [ 'wpseo', 'msverify' ],
		'pinterest' => [ 'wpseo_social', 'pinterestverify' ],
		'baidu'     => [ 'wpseo', 'baiduverify' ],
	];

	/** Yoast's site verification codes Heirloom has no setting for: label => `wpseo` field. */
	private const VERIFICATION_UNSUPPORTED = [
		'Yandex' => 'yandexverify',
		'Ahrefs' => 'ahrefsverify',
	];

	/**
	 * Heirloom's `titles.*` key => the `wpseo_titles` template Yoast used for those
	 * pages. The front page and the posts page depend on Settings → Reading; see
	 * titleSources(). Heirloom has one template for all post types other than
	 * pages, and one for all taxonomies: posts and categories set them.
	 */
	private const TITLES = [
		'post'     => 'title-post',
		'page'     => 'title-page',
		'term'     => 'title-tax-category',
		'author'   => 'title-author-wpseo',
		'archive'  => 'title-archive-wpseo',
		'search'   => 'title-search-wpseo',
		'notfound' => 'title-404-wpseo',
	];

	/**
	 * Yoast's built-in title formats (in English, as Yoast ships them) for the
	 * templates Heirloom reads. Yoast prints these wherever its stored format is
	 * empty (every Yoast presentation falls back to get_title_default()), so an
	 * empty one is carried over as this.
	 */
	private const YOAST_TITLE_DEFAULTS = [
		'title-home-wpseo'    => '%%sitename%% %%page%% %%sep%% %%sitedesc%%',
		'title-post'          => '%%title%% %%page%% %%sep%% %%sitename%%',
		'title-page'          => '%%title%% %%page%% %%sep%% %%sitename%%',
		'title-tax-category'  => '%%term_title%% Archives %%page%% %%sep%% %%sitename%%',
		'title-tax-post_tag'  => '%%term_title%% Archives %%page%% %%sep%% %%sitename%%',
		'title-author-wpseo'  => '%%name%%, Author at %%sitename%% %%page%%',
		'title-archive-wpseo' => '%%date%% %%page%% %%sep%% %%sitename%%',
		'title-search-wpseo'  => 'You searched for %%searchphrase%% %%page%% %%sep%% %%sitename%%',
		'title-404-wpseo'     => 'Page not found %%sep%% %%sitename%%',
	];

	/** Yoast's title variables => Heirloom's. Any other `%%…%%` keeps the template from coming over. */
	private const TITLE_VARS = [
		'%%title%%'            => '%title%',
		'%%sitename%%'         => '%sitename%',
		'%%sitedesc%%'         => '%tagline%',
		'%%sep%%'              => '%sep%',
		'%%page%%'             => '%pagination%', // "– Page 2 of 5" from page 2 on, in both.
		'%%pagenumber%%'       => '%page%',
		'%%term_title%%'       => '%term_title%',
		'%%name%%'             => '%author%',
		'%%searchphrase%%'     => '%search%',
		'%%archive_title%%'    => '%archive_title%',
		'%%category%%'         => '%category%',
		'%%primary_category%%' => '%category%',
		'%%excerpt%%'          => '%excerpt%',
	];

	/**
	 * Yoast's title separator choices => the character Yoast printed. (Yoast's
	 * "sc-lt" prints ">" and "sc-gt" prints "<": its own list has them that way.)
	 */
	private const SEPARATORS = [
		'sc-dash'   => '-',
		'sc-ndash'  => '–',
		'sc-mdash'  => '—',
		'sc-colon'  => ':',
		'sc-middot' => '·',
		'sc-bull'   => '•',
		'sc-star'   => '*',
		'sc-smstar' => '⋆',
		'sc-pipe'   => '|',
		'sc-tilde'  => '~',
		'sc-laquo'  => '«',
		'sc-raquo'  => '»',
		'sc-lt'     => '>',
		'sc-gt'     => '<',
	];

	/**
	 * Yoast's archive noindex switches (`wpseo_titles`) behind each Heirloom
	 * `robots.*` setting. Yoast's "disable" switches redirected those archives
	 * to the home page, so search engines never had them either: noindex is
	 * Heirloom's nearest (carryOverReport() says so).
	 */
	private const ROBOTS = [
		'noindex_author' => [ 'noindex-author-wpseo', 'disable-author' ],
		'noindex_date'   => [ 'noindex-archive-wpseo', 'disable-date' ],
		'noindex_tag'    => [ 'noindex-tax-post_tag' ],
	];

	/**
	 * The user-profile fields Yoast adds and lists as the site Person's sameAs
	 * (its schema Person generator), in its order. `twitter` holds a username.
	 */
	private const PERSON_PROFILES = [ 'facebook', 'instagram', 'linkedin', 'pinterest', 'twitter', 'myspace', 'youtube', 'soundcloud', 'tumblr', 'wikipedia' ];

	/**
	 * The settings carried over, in groups an admin ticks separately on the
	 * Tools tab: `verification` (site verification codes), `feed` (the RSS
	 * attribution line), `titles` (title formats, the separator and the home
	 * page description), since 0.7.34 `robots` (noindex for author, date
	 * and tag archives), `social` (the default share image and X username) and
	 * `identity` (who the site's structured data says it represents), and since
	 * 0.7.36 `breadcrumbs` (Yoast's breadcrumb settings).
	 */
	public const GROUPS = [ 'verification', 'feed', 'titles', 'robots', 'social', 'identity', 'breadcrumbs' ];

	/** Yoast's breadcrumb text settings => Heirloom's `breadcrumbs.*` key. */
	private const BREADCRUMB_TEXT = [
		'breadcrumbs-home'          => 'home_label',
		'breadcrumbs-sep'           => 'separator',
		'breadcrumbs-prefix'        => 'prefix',
		'breadcrumbs-archiveprefix' => 'archive_prefix',
		'breadcrumbs-searchprefix'  => 'search_prefix',
		'breadcrumbs-404crumb'      => 'notfound_label',
	];

	/** Heirloom text settings with a non-empty default: replaced while at it, like the title formats. */
	private const AT_DEFAULT_TEXT = [ 'breadcrumbs.home_label', 'breadcrumbs.separator' ];

	/**
	 * What carryOverSettings() would change now, by group (only groups with
	 * something to change, in self::GROUPS order).
	 *
	 * @return array<string,string[]> group => dotted paths
	 */
	public static function pending(): array {
		$out = [];
		foreach ( self::carryOverSettings( true ) as $path ) {
			$out[ self::groupOf( $path ) ][] = $path;
		}
		return array_intersect_key( array_merge( array_fill_keys( self::GROUPS, [] ), $out ), $out );
	}

	/** The group a carried-over setting belongs to: the separator goes with the title formats, `schema.*` is `identity`. */
	public static function groupOf( string $path ): string {
		if ( 'general.separator' === $path ) {
			return 'titles';
		}
		$prefix = strstr( $path, '.', true ) ?: $path;
		return 'schema' === $prefix ? 'identity' : $prefix;
	}

	/**
	 * The title settings a carry-over would change, as Heirloom has them now and
	 * as they would become, for the Tools tab preview.
	 *
	 * @param string[] $paths carryOverSettings()'s result.
	 * @return array<int,array{label:string,from:string,to:string}>
	 */
	public static function titleChanges( array $paths ): array {
		$options = new Options();
		$out     = [];
		if ( in_array( 'general.separator', $paths, true ) ) {
			$out[] = [ 'label' => __( 'Separator', 'heirloom-seo' ), 'from' => $options->str( 'general.separator' ), 'to' => (string) self::separator() ];
		}
		$yoast = self::titleTemplates();
		foreach ( self::titleLabels() as $key => $label ) {
			if ( in_array( "titles.{$key}", $paths, true ) && null !== ( $yoast[ $key ] ?? null ) ) {
				$out[] = [ 'label' => $label, 'from' => $options->str( "titles.{$key}" ), 'to' => Text::template( $yoast[ $key ] ) ];
			}
		}
		$desc = self::frontDescription()['text'];
		if ( in_array( 'titles.front_desc', $paths, true ) && null !== $desc ) {
			$out[] = [ 'label' => __( 'Front page description', 'heirloom-seo' ), 'from' => $options->str( 'titles.front_desc' ), 'to' => $desc ];
		}
		return $out;
	}

	/**
	 * The robots, social and identity settings a carry-over would change, as
	 * Heirloom has them now and as they would become, for the Tools tab preview.
	 *
	 * @param string[] $paths carryOverSettings()'s result.
	 * @return array<int,array{label:string,from:string,to:string}>
	 */
	public static function settingChanges( array $paths ): array {
		$options  = new Options();
		$labels   = self::settingLabels();
		$proposed = self::proposedSettings();
		$out      = [];
		foreach ( $paths as $path ) {
			if ( ! array_key_exists( $path, $proposed ) || ! isset( $labels[ $path ] ) ) {
				continue;
			}
			$out[] = [
				'label' => $labels[ $path ],
				'from'  => self::describe( $path, $options->get( $path ) ),
				'to'    => self::describe( $path, $proposed[ $path ] ),
			];
		}
		return $out;
	}

	/** @return array<string,string> group => its name, as a phrase that fits after "Yoast's". */
	public static function groupLabels(): array {
		return [
			'verification' => __( 'site verification codes', 'heirloom-seo' ),
			'feed'         => __( 'RSS attribution setting', 'heirloom-seo' ),
			'titles'       => __( 'title formats and separator', 'heirloom-seo' ),
			'robots'       => __( 'noindex settings for author, date and tag archives', 'heirloom-seo' ),
			'social'       => __( 'default share image and X username', 'heirloom-seo' ),
			'identity'     => __( 'site identity for structured data', 'heirloom-seo' ),
			'breadcrumbs'  => __( 'breadcrumb settings', 'heirloom-seo' ),
		];
	}

	/**
	 * Carry Yoast's site-wide settings over where Heirloom's default would change
	 * what the site puts out:
	 *
	 * - The feed attribution line. Yoast adds its RSS "before" / "after" text to
	 *   every feed item, Heirloom its own line. A site that cleared both texts in
	 *   Yoast had no line, and Heirloom's default would add one to every item,
	 *   and to every newsletter built from the feed. Set only if Heirloom has
	 *   never stored it, so a choice saved on the settings page stands.
	 * - Site verification codes (Google, Bing, Pinterest, Baidu). Yoast printed
	 *   them on the home page; without them a search console that verified the
	 *   site by its meta tag re-checks, finds no tag and eventually drops the
	 *   site's verified ownership. Each fills only an empty Heirloom field, so a
	 *   code entered in Heirloom stands.
	 * - Title formats and the title separator. Heirloom's defaults differ from
	 *   Yoast's (posts get "by <author>", term archives lose "Archives", the
	 *   separator is an en dash rather than a hyphen), so every title on the site
	 *   changed. Each replaces only a Heirloom value still at its default: saving
	 *   a settings tab stores every field, so a stored default records no choice,
	 *   and an edited one stands. A Yoast template with a variable Heirloom
	 *   cannot print is left out (carryOverReport() names it).
	 * - Since 0.7.34 robots, social and identity, and since 0.7.36 breadcrumbs
	 *   (self::breadcrumbSettings()): switches, Represents, the home label and
	 *   the separator replace a value still at its default; other text fills an
	 *   empty field.
	 *
	 * Run for every group on the first activation; since 0.7.32 otherwise only
	 * from the Tools tab (pending() previews it, the admin ticks the groups) or
	 * `wp heirloom-seo import yoast --settings-only`. The post import used to run
	 * it too, and a click meant for per-post data rewrote every title format.
	 *
	 * @param bool     $dry_run Report only.
	 * @param string[] $groups  Which of self::GROUPS to carry over.
	 * @return string[] The settings changed (would be, on a dry run), as dotted
	 *                  paths: `feed.rss_attribution`, `verification.google`,
	 *                  `general.separator`, `titles.post`, …
	 */
	public static function carryOverSettings( bool $dry_run = false, array $groups = self::GROUPS ): array {
		$options = new Options();
		$stored  = $options->raw();
		$changed = [];

		$feed = is_array( $stored['feed'] ?? null ) ? $stored['feed'] : [];
		if ( in_array( 'feed', $groups, true ) && ! array_key_exists( 'rss_attribution', $feed ) && self::rssTextCleared() ) {
			$feed['rss_attribution'] = false;
			$stored['feed']          = $feed;
			$changed[]               = 'feed.rss_attribution';
		}

		$codes = is_array( $stored['verification'] ?? null ) ? $stored['verification'] : [];
		foreach ( in_array( 'verification', $groups, true ) ? self::verificationCodes() : [] as $key => $code ) {
			if ( ! is_string( $codes[ $key ] ?? null ) || '' === trim( $codes[ $key ] ) ) {
				$codes[ $key ]          = $code;
				$stored['verification'] = $codes;
				$changed[]              = "verification.{$key}";
			}
		}

		$defaults = $options->defaults();
		if ( in_array( 'titles', $groups, true ) ) {
			$general   = is_array( $stored['general'] ?? null ) ? $stored['general'] : [];
			$separator = self::separator();
			if ( null !== $separator && self::atDefault( $general, 'separator', $defaults['general'] ) && $separator !== ( $general['separator'] ?? $defaults['general']['separator'] ) ) {
				$general['separator'] = $separator;
				$stored['general']    = $general;
				$changed[]            = 'general.separator';
			}

			$titles = is_array( $stored['titles'] ?? null ) ? $stored['titles'] : [];
			foreach ( self::titleTemplates() as $key => $template ) {
				// Sanitized as the Titles tab would: WP-CLI and first activation run without its sanitizer.
				$template = null === $template ? null : Text::template( $template );
				if ( null !== $template && '' !== $template && self::atDefault( $titles, $key, $defaults['titles'] ) && $template !== ( $titles[ $key ] ?? $defaults['titles'][ $key ] ) ) {
					$titles[ $key ]   = $template;
					$stored['titles'] = $titles;
					$changed[]        = "titles.{$key}";
				}
			}

			// The home page description fills an empty field (0.7.34).
			$desc = self::frontDescription()['text'];
			if ( null !== $desc && self::blankSetting( $titles['front_desc'] ?? null ) ) {
				$titles['front_desc'] = $desc;
				$stored['titles']     = $titles;
				$changed[]            = 'titles.front_desc';
			}
		}

		// Robots switches and Represents replace a value still at its default
		// (like the title formats); text fields only fill an empty one (like
		// the verification codes).
		$proposed = self::proposedSettings();
		foreach ( $proposed as $path => $value ) {
			if ( ! in_array( self::groupOf( $path ), $groups, true ) ) {
				continue;
			}
			[ $section, $key ] = explode( '.', $path, 2 );
			$current           = is_array( $stored[ $section ] ?? null ) ? $stored[ $section ] : [];
			if ( is_bool( $value ) || 'schema.site_represents' === $path ) {
				$replace = self::atDefault( $current, $key, $defaults[ $section ] ) && $value !== ( $current[ $key ] ?? $defaults[ $section ][ $key ] );
			} elseif ( in_array( $path, self::AT_DEFAULT_TEXT, true ) ) {
				// "»" and Heirloom's "&raquo;" print the same: no change to offer.
				$replace = self::atDefault( $current, $key, $defaults[ $section ] ) && ! self::samePrinted( (string) $value, (string) ( $current[ $key ] ?? $defaults[ $section ][ $key ] ) );
			} else {
				$replace = 'schema.person_id' === $path ? (int) ( $current[ $key ] ?? 0 ) <= 0 : self::blankSetting( $current[ $key ] ?? null );
			}
			if ( $replace ) {
				$current[ $key ]    = $value;
				$stored[ $section ] = $current;
				$changed[]          = $path;
			}
		}

		if ( $changed && ! $dry_run ) {
			$options->save( $stored );
		}
		return $changed;
	}

	/** An unset or whitespace-only text setting. */
	private static function blankSetting( mixed $value ): bool {
		return ! is_string( $value ) || '' === trim( $value );
	}

	/** Whether two texts print the same once their HTML entities are decoded. */
	private static function samePrinted( string $a, string $b ): bool {
		return html_entity_decode( $a, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === html_entity_decode( $b, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** A Yoast switch as Yoast read it (stored as a bool, older versions as "on" or 1). */
	private static function yoastOn( mixed $value ): bool {
		return in_array( $value, [ true, 1, '1', 'on' ], true );
	}

	/**
	 * Yoast's breadcrumb settings in Heirloom's `breadcrumbs.*` terms (0.7.36),
	 * only those Yoast stored, and only with Yoast's settings in the database
	 * (a theme's call on a site that never had Yoast stays off):
	 *
	 * - `theme_call`: whether the theme's yoast_breadcrumb() printed a trail.
	 *   Yoast's "Enable breadcrumbs for your theme" decided it, unless the theme
	 *   declared yoast-seo-breadcrumbs support (always on, whatever the switch).
	 * - The texts (self::BREADCRUMB_TEXT). The separator and prefix keep HTML
	 *   (an icon), as Yoast allowed; the crumb texts are plain, so one Yoast
	 *   wrote as HTML only is left out (carryOverReport() says so). An empty
	 *   home label means no home crumb, as under Yoast; other empty texts keep
	 *   Heirloom's wording.
	 * - `blog_page`, `bold_last`: Yoast's switches of the same meaning.
	 * - `post_category`: Yoast's taxonomy for post breadcrumbs. Its default was
	 *   None (a post's trail went Home » post), Heirloom's the primary category.
	 *   Another taxonomy has no Heirloom match and is left out.
	 *
	 * @param array<string,mixed> $titles Yoast's wpseo_titles.
	 * @return array<string,bool|string>
	 */
	private static function breadcrumbSettings( array $titles ): array {
		if ( ! $titles ) {
			return [];
		}
		$out     = [];
		$support = current_theme_supports( 'yoast-seo-breadcrumbs' );
		if ( $support || array_key_exists( 'breadcrumbs-enable', $titles ) ) {
			$out['breadcrumbs.theme_call'] = $support || self::yoastOn( $titles['breadcrumbs-enable'] ?? false );
		}

		foreach ( self::BREADCRUMB_TEXT as $field => $key ) {
			$raw = $titles[ $field ] ?? null;
			if ( ! is_string( $raw ) ) {
				continue;
			}
			// As the Advanced tab sanitizes each field.
			$value = in_array( $key, [ 'separator', 'prefix' ], true ) ? wp_kses_post( $raw ) : sanitize_text_field( $raw );
			if ( in_array( $key, [ 'home_label', 'separator' ], true ) ) {
				if ( '' === trim( $value ) && '' !== trim( $raw ) ) {
					continue; // HTML only, nothing Heirloom can print.
				}
				$out[ "breadcrumbs.{$key}" ] = 'home_label' === $key ? trim( $value ) : $value;
			} elseif ( '' !== trim( $value ) ) {
				$out[ "breadcrumbs.{$key}" ] = trim( $value );
			}
		}

		foreach ( [ 'breadcrumbs-display-blog-page' => 'blog_page', 'breadcrumbs-boldlast' => 'bold_last' ] as $field => $key ) {
			if ( array_key_exists( $field, $titles ) ) {
				$out[ "breadcrumbs.{$key}" ] = self::yoastOn( $titles[ $field ] );
			}
		}

		if ( array_key_exists( 'post_types-post-maintax', $titles ) ) {
			$taxonomy = (string) $titles['post_types-post-maintax'];
			if ( 'category' === $taxonomy || '' === $taxonomy || '0' === $taxonomy ) {
				$out['breadcrumbs.post_category'] = 'category' === $taxonomy;
			}
		}
		return $out;
	}

	/**
	 * Yoast's robots, social and identity settings in Heirloom's terms, by
	 * dotted path; only those Yoast stored a usable value for.
	 *
	 * - `robots.*`: noindex for author, date and tag archives (self::ROBOTS).
	 * - `social.default_image`, `social.twitter_site`: Yoast's default share
	 *   image and X username.
	 * - `schema.*`: Organization or Person; for an organization its name, logo
	 *   and the profile URLs Yoast listed as its sameAs (Facebook, X, others);
	 *   for a person, the user, and as sameAs what Yoast read from that user's
	 *   profile (website and the social fields Yoast added, self::PERSON_PROFILES).
	 *   Heirloom's sameAs is the site-wide setting, not the user's profile.
	 *
	 * @return array<string,bool|string|int>
	 */
	private static function proposedSettings(): array {
		$titles = get_option( 'wpseo_titles' );
		$social = get_option( 'wpseo_social' );
		$titles = is_array( $titles ) ? $titles : [];
		$social = is_array( $social ) ? $social : [];
		$out    = [];

		foreach ( self::ROBOTS as $key => $fields ) {
			$known = false;
			$on    = false;
			foreach ( $fields as $field ) {
				if ( array_key_exists( $field, $titles ) ) {
					$known = true;
					$on    = $on || in_array( $titles[ $field ], [ true, 1, '1', 'on' ], true );
				}
			}
			if ( $known ) {
				$out[ "robots.{$key}" ] = $on;
			}
		}

		$image = self::httpUrl( $social['og_default_image'] ?? null );
		if ( '' !== $image ) {
			$out['social.default_image'] = $image;
		}
		$handle = self::twitterHandle( $social['twitter_site'] ?? null );
		if ( '' !== $handle ) {
			$out['social.twitter_site'] = '@' . $handle;
		}

		if ( array_key_exists( 'company_or_person', $titles ) ) {
			if ( 'person' === $titles['company_or_person'] ) {
				// A person needs the user Yoast named; without one, nothing changes.
				$user_id = (int) ( $titles['company_or_person_user_id'] ?? 0 );
				$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
				if ( $user ) {
					$out['schema.site_represents'] = 'person';
					$out['schema.person_id']       = $user_id;

					// The Person's sameAs under Yoast: the profile's Website, then its social fields.
					$profiles = [ self::httpUrl( $user->user_url ?? null ) ];
					foreach ( self::PERSON_PROFILES as $field ) {
						$value      = get_user_meta( $user_id, $field, true );
						$x          = 'twitter' === $field ? self::twitterHandle( $value ) : '';
						$profiles[] = 'twitter' === $field ? ( '' === $x ? '' : 'https://x.com/' . $x ) : self::httpUrl( $value );
					}
					$profiles = array_values( array_unique( array_filter( $profiles ) ) );
					if ( $profiles ) {
						$out['schema.sameas'] = implode( "\n", $profiles );
					}
				}
			} else {
				$out['schema.site_represents'] = 'organization';
				$name = is_string( $titles['company_name'] ?? null ) ? sanitize_text_field( $titles['company_name'] ) : '';
				if ( '' !== $name ) {
					$out['schema.org_name'] = $name;
				}
				$logo = self::httpUrl( $titles['company_logo'] ?? null );
				if ( '' !== $logo ) {
					$out['schema.org_logo'] = $logo;
				}
				$profiles = [ self::httpUrl( $social['facebook_site'] ?? null ) ];
				if ( '' !== $handle ) {
					$profiles[] = 'https://x.com/' . $handle;
				}
				foreach ( is_array( $social['other_social_urls'] ?? null ) ? $social['other_social_urls'] : [] as $url ) {
					$profiles[] = self::httpUrl( $url );
				}
				$profiles = array_values( array_unique( array_filter( $profiles ) ) );
				if ( $profiles ) {
					$out['schema.sameas'] = implode( "\n", $profiles );
				}
			}
		}
		return $out + self::breadcrumbSettings( $titles );
	}

	/** An http(s) URL, sanitized; '' for anything else. */
	private static function httpUrl( mixed $url ): string {
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return '';
		}
		$url = esc_url_raw( trim( $url ), [ 'http', 'https' ] );
		return 1 === preg_match( '#^https?://[^/\s]+#i', $url ) ? $url : '';
	}

	/** An X / Twitter username without the "@" (Yoast also accepted a profile URL); '' when it isn't one. */
	private static function twitterHandle( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( 1 === preg_match( '#^https?://(?:www\.)?(?:twitter|x)\.com/([A-Za-z0-9_]{1,15})/?$#i', $value, $m ) ) {
			return $m[1];
		}
		$value = ltrim( $value, '@' );
		return 1 === preg_match( '/^[A-Za-z0-9_]{1,15}$/', $value ) ? $value : '';
	}

	/**
	 * Yoast's home page meta description (`metadesc-home-wpseo`) in Heirloom's
	 * variables. Yoast used it only while the front page lists the latest posts
	 * (with a static front page, the page's own description, which the post
	 * import brings), so it is left out otherwise.
	 *
	 * @return array{text:?string,unknown:string[]} `unknown`: Yoast variables Heirloom has no match for.
	 */
	private static function frontDescription(): array {
		$yoast = get_option( 'wpseo_titles' );
		if ( ! is_array( $yoast ) || 'page' === get_option( 'show_on_front' ) ) {
			return [
				'text'    => null,
				'unknown' => [],
			];
		}
		$result = self::titleTemplate( $yoast['metadesc-home-wpseo'] ?? null, false );
		$text   = null === $result['template'] ? null : Text::template( $result['template'] );
		return [
			'text'    => '' === $text ? null : $text,
			'unknown' => $result['unknown'],
		];
	}

	/** @return array<string,string> dotted path => its label in Heirloom's settings. */
	private static function settingLabels(): array {
		return [
			'robots.noindex_author'  => __( 'Author archives', 'heirloom-seo' ),
			'robots.noindex_date'    => __( 'Date archives', 'heirloom-seo' ),
			'robots.noindex_tag'     => __( 'Tag archives', 'heirloom-seo' ),
			'social.default_image'   => __( 'Default share image', 'heirloom-seo' ),
			'social.twitter_site'    => __( 'X / Twitter username', 'heirloom-seo' ),
			'schema.site_represents' => __( 'Site represents', 'heirloom-seo' ),
			'schema.person_id'       => __( 'Person', 'heirloom-seo' ),
			'schema.org_name'        => __( 'Organization name', 'heirloom-seo' ),
			'schema.org_logo'        => __( 'Organization logo', 'heirloom-seo' ),
			'schema.sameas'          => __( 'Social profile URLs', 'heirloom-seo' ),
			// As the Advanced tab's rows.
			'breadcrumbs.theme_call'     => __( 'Theme’s Yoast breadcrumbs', 'heirloom-seo' ),
			'breadcrumbs.home_label'     => __( 'Home label', 'heirloom-seo' ),
			'breadcrumbs.separator'      => __( 'Separator', 'heirloom-seo' ),
			'breadcrumbs.prefix'         => __( 'Prefix', 'heirloom-seo' ),
			'breadcrumbs.post_category'  => __( 'Category in post trails', 'heirloom-seo' ),
			'breadcrumbs.blog_page'      => __( 'Blog page in post trails', 'heirloom-seo' ),
			'breadcrumbs.bold_last'      => __( 'Bold last crumb', 'heirloom-seo' ),
			'breadcrumbs.archive_prefix' => __( 'Archive prefix', 'heirloom-seo' ),
			'breadcrumbs.search_prefix'  => __( 'Search prefix', 'heirloom-seo' ),
			'breadcrumbs.notfound_label' => __( '404 page crumb', 'heirloom-seo' ),
		];
	}

	/** A setting's value as the preview shows it. */
	private static function describe( string $path, mixed $value ): string {
		if ( str_starts_with( $path, 'robots.' ) ) {
			return $value ? 'noindex' : 'index';
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'on', 'heirloom-seo' ) : __( 'off', 'heirloom-seo' );
		}
		if ( 'schema.person_id' === $path ) {
			$user = (int) $value > 0 ? get_userdata( (int) $value ) : false;
			return $user ? (string) $user->display_name : '';
		}
		if ( 'schema.site_represents' === $path ) {
			return [
				'organization'  => __( 'Organization', 'heirloom-seo' ),
				'localbusiness' => __( 'Local business', 'heirloom-seo' ),
				'person'        => __( 'Person', 'heirloom-seo' ),
			][ (string) $value ] ?? (string) $value;
		}
		return str_replace( "\n", ', ', (string) $value );
	}

	/**
	 * What carryOverSettings() changed, and what it could not carry over, as
	 * sentences for the import screen and WP-CLI.
	 *
	 * @param string[] $changed carryOverSettings()'s result.
	 * @return array{notes:string[],warnings:string[]}
	 */
	public static function carryOverReport( array $changed, bool $dry_run = false ): array {
		$notes = [];
		if ( in_array( 'feed.rss_attribution', $changed, true ) ) {
			$notes[] = $dry_run
				? __( 'Would turn off the RSS attribution line: Yoast\'s RSS before/after text is empty, so its feed had none.', 'heirloom-seo' )
				: __( 'Turned off the RSS attribution line: Yoast\'s RSS before/after text is empty, so its feed had none.', 'heirloom-seo' );
		}

		$labels = [
			'google'    => 'Google',
			'bing'      => 'Bing',
			'pinterest' => 'Pinterest',
			'baidu'     => 'Baidu',
		];
		$codes  = [];
		foreach ( $labels as $key => $label ) {
			if ( in_array( "verification.{$key}", $changed, true ) ) {
				$codes[] = $label;
			}
		}
		if ( $codes ) {
			/* translators: %s: search engines, e.g. "Google, Bing". */
			$notes[] = sprintf( $dry_run ? __( 'Would carry over Yoast\'s site verification codes: %s.', 'heirloom-seo' ) : __( 'Carried over Yoast\'s site verification codes: %s.', 'heirloom-seo' ), implode( ', ', $codes ) );
		}

		if ( in_array( 'general.separator', $changed, true ) ) {
			/* translators: %s: the separator character, e.g. "-". */
			$notes[] = sprintf( $dry_run ? __( 'Would carry over Yoast\'s title separator (%s).', 'heirloom-seo' ) : __( 'Carried over Yoast\'s title separator (%s).', 'heirloom-seo' ), (string) self::separator() );
		}

		$labels = self::titleLabels();
		$titles = [];
		foreach ( $labels as $key => $label ) {
			if ( in_array( "titles.{$key}", $changed, true ) ) {
				$titles[] = $label;
			}
		}
		if ( $titles ) {
			/* translators: %s: title settings, e.g. "Posts, Pages, Category / tag". */
			$notes[] = sprintf( $dry_run ? __( 'Would carry over Yoast\'s title formats: %s.', 'heirloom-seo' ) : __( 'Carried over Yoast\'s title formats: %s.', 'heirloom-seo' ), implode( ', ', $titles ) );
		}
		if ( in_array( 'titles.front_desc', $changed, true ) ) {
			$notes[] = $dry_run
				? __( 'Would carry over Yoast\'s home page meta description.', 'heirloom-seo' )
				: __( 'Carried over Yoast\'s home page meta description.', 'heirloom-seo' );
		}

		$proposed = self::proposedSettings();
		$hidden   = [];
		$shown    = [];
		foreach ( [ 'noindex_author' => __( 'author archives', 'heirloom-seo' ), 'noindex_date' => __( 'date archives', 'heirloom-seo' ), 'noindex_tag' => __( 'tag archives', 'heirloom-seo' ) ] as $key => $label ) {
			if ( in_array( "robots.{$key}", $changed, true ) ) {
				if ( ! empty( $proposed[ "robots.{$key}" ] ) ) {
					$hidden[] = $label;
				} else {
					$shown[] = $label;
				}
			}
		}
		if ( $hidden ) {
			/* translators: %s: archive types, e.g. "author archives, tag archives". */
			$notes[] = sprintf( $dry_run ? __( 'Would hide these from search engines (noindex), as Yoast did: %s.', 'heirloom-seo' ) : __( 'Now hidden from search engines (noindex), as under Yoast: %s.', 'heirloom-seo' ), implode( ', ', $hidden ) );
		}
		if ( $shown ) {
			/* translators: %s: archive types, e.g. "date archives". */
			$notes[] = sprintf( $dry_run ? __( 'Would let search engines index these, as Yoast did: %s.', 'heirloom-seo' ) : __( 'Search engines may now index these, as under Yoast: %s.', 'heirloom-seo' ), implode( ', ', $shown ) );
		}

		$setting_labels = self::settingLabels();
		$social         = [];
		$identity       = [];
		$crumbs         = [];
		foreach ( $changed as $path ) {
			if ( str_starts_with( $path, 'social.' ) && isset( $setting_labels[ $path ] ) ) {
				$social[] = $setting_labels[ $path ];
			} elseif ( str_starts_with( $path, 'schema.' ) && isset( $setting_labels[ $path ] ) ) {
				$identity[] = $setting_labels[ $path ];
			} elseif ( str_starts_with( $path, 'breadcrumbs.' ) && isset( $setting_labels[ $path ] ) ) {
				$crumbs[] = $setting_labels[ $path ];
			}
		}
		if ( $social ) {
			/* translators: %s: settings, e.g. "Default share image, X / Twitter username". */
			$notes[] = sprintf( $dry_run ? __( 'Would carry over Yoast\'s social settings: %s.', 'heirloom-seo' ) : __( 'Carried over Yoast\'s social settings: %s.', 'heirloom-seo' ), implode( ', ', $social ) );
		}
		if ( $identity ) {
			/* translators: %s: settings, e.g. "Organization name, Organization logo". */
			$notes[] = sprintf( $dry_run ? __( 'Would carry over Yoast\'s site identity for structured data: %s.', 'heirloom-seo' ) : __( 'Carried over Yoast\'s site identity for structured data: %s.', 'heirloom-seo' ), implode( ', ', $identity ) );
		}
		if ( $crumbs ) {
			/* translators: %s: settings, e.g. "Separator, Home label". */
			$notes[] = sprintf( $dry_run ? __( 'Would carry over Yoast\'s breadcrumb settings: %s.', 'heirloom-seo' ) : __( 'Carried over Yoast\'s breadcrumb settings: %s.', 'heirloom-seo' ), implode( ', ', $crumbs ) );
		}

		$warnings = [];
		$missing  = self::unsupportedVerification();
		if ( $missing ) {
			/* translators: %s: services, e.g. "Yandex, Ahrefs". */
			$warnings[] = sprintf( __( 'Heirloom SEO has no setting for these Yoast site verification codes: %s. Without Yoast their meta tags are gone, so verify the site with those services another way (a DNS record, for example).', 'heirloom-seo' ), implode( ', ', $missing ) );
		}

		// Formats left out for a variable Heirloom can't print, where Heirloom's
		// own is still the default (those titles change from Yoast's).
		$yoast    = get_option( 'wpseo_titles' );
		$options  = new Options();
		$stored   = $options->raw();
		$stored   = is_array( $stored['titles'] ?? null ) ? $stored['titles'] : [];
		$defaults = $options->defaults()['titles'];
		$left_out = [];
		foreach ( is_array( $yoast ) ? self::titleSources() : [] as $key => $source ) {
			$unknown = self::titleTemplate( self::yoastFormat( $yoast, $source ), 'archive' === $key )['unknown'];
			if ( $unknown && ! in_array( "titles.{$key}", $changed, true ) && self::atDefault( $stored, $key, $defaults ) ) {
				$left_out[] = $labels[ $key ] . ' (' . implode( ' ', $unknown ) . ')';
			}
		}
		if ( $left_out ) {
			/* translators: %s: title settings and the Yoast variables they use, e.g. "Posts (%%currentyear%%)". */
			$warnings[] = sprintf( __( 'Heirloom SEO has no variable for some of Yoast\'s title formats, so these keep Heirloom SEO\'s own: %s. Edit them under Titles if they should match.', 'heirloom-seo' ), implode( ', ', $left_out ) );
		}

		$front = self::frontDescription();
		if ( $front['unknown'] && ! in_array( 'titles.front_desc', $changed, true ) && self::blankSetting( $stored['front_desc'] ?? null ) ) {
			/* translators: %s: Yoast variables, e.g. "%%currentyear%%". */
			$warnings[] = sprintf( __( 'Yoast\'s home page meta description uses variables Heirloom SEO has no match for (%s), so it isn\'t carried over. Write one under Titles → Front page description.', 'heirloom-seo' ), implode( ' ', $front['unknown'] ) );
		}

		$yoast_titles = is_array( $yoast ) ? $yoast : [];
		$disabled     = [];
		if ( in_array( $yoast_titles['disable-author'] ?? false, [ true, 1, '1', 'on' ], true ) ) {
			$disabled[] = __( 'author archives', 'heirloom-seo' );
		}
		if ( in_array( $yoast_titles['disable-date'] ?? false, [ true, 1, '1', 'on' ], true ) ) {
			$disabled[] = __( 'date archives', 'heirloom-seo' );
		}
		if ( $disabled ) {
			/* translators: %s: archive types, e.g. "author archives, date archives". */
			$warnings[] = sprintf( __( 'Yoast had turned off %s (it sent them to the home page). Heirloom SEO shows them; carrying over Yoast\'s noindex settings hides them from search engines.', 'heirloom-seo' ), implode( ', ', $disabled ) );
		}
		if ( in_array( $yoast_titles['noindex-tax-category'] ?? false, [ true, 1, '1', 'on' ], true ) ) {
			$warnings[] = __( 'Yoast hid category archives from search engines. Heirloom SEO has no site-wide setting for that: tick “Hide this archive from search engines” on each category that should stay hidden.', 'heirloom-seo' );
		}

		// Breadcrumbs (0.7.36): a taxonomy for post trails Heirloom can't show,
		// and crumb texts Yoast wrote as HTML only, where Heirloom's is untouched.
		$maintax = $yoast_titles['post_types-post-maintax'] ?? null;
		if ( is_string( $maintax ) && ! in_array( $maintax, [ '', '0', 'category' ], true ) ) {
			$taxonomy = get_taxonomy( $maintax );
			$name     = is_object( $taxonomy ) && isset( $taxonomy->labels->singular_name ) ? (string) $taxonomy->labels->singular_name : $maintax;
			/* translators: %s: a taxonomy, e.g. "Tag". */
			$warnings[] = sprintf( __( 'Yoast’s breadcrumbs showed a post’s %s. Heirloom SEO’s show its primary category, or nothing between Home and the post with “Category in post trails” turned off (Advanced).', 'heirloom-seo' ), $name );
		}
		$crumb_stored   = is_array( $options->raw()['breadcrumbs'] ?? null ) ? $options->raw()['breadcrumbs'] : [];
		$crumb_defaults = $options->defaults()['breadcrumbs'];
		$html_only      = [];
		foreach ( self::BREADCRUMB_TEXT as $field => $key ) {
			$raw = $yoast_titles[ $field ] ?? null;
			if ( ! in_array( $key, [ 'separator', 'prefix' ], true ) && is_string( $raw ) && '' !== trim( $raw ) && '' === sanitize_text_field( $raw )
				&& self::atDefault( $crumb_stored, $key, $crumb_defaults ) ) {
				$html_only[] = $setting_labels[ "breadcrumbs.{$key}" ];
			}
		}
		if ( $html_only ) {
			/* translators: %s: settings, e.g. "Home label". */
			$warnings[] = sprintf( __( 'Yoast’s breadcrumb texts here are HTML only (an icon, perhaps), and Heirloom SEO’s are plain text, so they aren’t carried over: %s. Set them under Advanced.', 'heirloom-seo' ), implode( ', ', $html_only ) );
		}

		// One format covers every taxonomy; categories set it.
		if ( in_array( 'titles.term', $changed, true ) && is_array( $yoast )
			&& trim( (string) self::yoastFormat( $yoast, 'title-tax-post_tag' ) ) !== trim( (string) self::yoastFormat( $yoast, 'title-tax-category' ) ) ) {
			$warnings[] = $dry_run
				? __( 'Heirloom SEO has one title format for category and tag archives. Yoast\'s category format would be carried over; Yoast had a different one for tags, so tag archive titles would change.', 'heirloom-seo' )
				: __( 'Heirloom SEO has one title format for category and tag archives. Yoast\'s category format was carried over; Yoast had a different one for tags, so tag archive titles change.', 'heirloom-seo' );
		}

		return [
			'notes'    => $notes,
			'warnings' => $warnings,
		];
	}

	/**
	 * Yoast's title formats in Heirloom's variables, by `titles.*` key: null for
	 * one Yoast didn't store or wrote with a variable Heirloom cannot print. A
	 * format Yoast stored empty is Yoast's built-in one, which Yoast printed.
	 * Empty without Yoast's settings.
	 *
	 * @return array<string,?string>
	 */
	public static function titleTemplates(): array {
		$yoast = get_option( 'wpseo_titles' );
		if ( ! is_array( $yoast ) ) {
			return [];
		}
		$out = [];
		foreach ( self::titleSources() as $key => $source ) {
			$out[ $key ] = self::titleTemplate( self::yoastFormat( $yoast, $source ), 'archive' === $key )['template'];
		}
		return $out;
	}

	/**
	 * Which Yoast template each Heirloom title came from: TITLES, plus the front
	 * page and the posts page, which follow Settings → Reading. With a static
	 * front page Yoast titles both as pages (title-page; a page's own Yoast
	 * title comes over with the post import and wins in Heirloom too). With
	 * latest posts on the front page it uses its home template, and there is
	 * no posts page.
	 *
	 * @return array<string,string> Heirloom `titles.*` key => `wpseo_titles` key.
	 */
	private static function titleSources(): array {
		$front = 'page' === get_option( 'show_on_front' )
			? [ 'front' => 'title-page', 'home' => 'title-page' ]
			: [ 'front' => 'title-home-wpseo' ];
		return $front + self::TITLES;
	}

	/**
	 * The format Yoast printed for one of its templates: the stored one, or its
	 * built-in one when it is stored empty. (Yoast stores every format it has; a
	 * missing one is left out, as nothing says what the site printed.)
	 *
	 * @param array<string,mixed> $yoast The `wpseo_titles` option.
	 */
	private static function yoastFormat( array $yoast, string $source ): mixed {
		$stored = $yoast[ $source ] ?? null;
		if ( is_string( $stored ) && '' === trim( $stored ) ) {
			return self::YOAST_TITLE_DEFAULTS[ $source ] ?? $stored;
		}
		return $stored;
	}

	/**
	 * One Yoast template in Heirloom's variables, whitespace collapsed. In the
	 * date archive template `%%date%%` (the period: "November 2026") becomes
	 * %archive_title%, WordPress's archive title ("Month: November 2026"), the
	 * closest Heirloom has; that template also titles post type archives here.
	 *
	 * @return array{template:?string,unknown:string[]} `unknown`: Yoast variables Heirloom has no match for.
	 */
	private static function titleTemplate( mixed $yoast, bool $archive ): array {
		if ( ! is_string( $yoast ) || '' === trim( $yoast ) ) {
			return [
				'template' => null,
				'unknown'  => [],
			];
		}
		$vars = self::TITLE_VARS + ( $archive ? [ '%%date%%' => '%archive_title%' ] : [] );
		$text = trim( (string) preg_replace( '/\s+/', ' ', strtr( $yoast, $vars ) ) );
		preg_match_all( '/%%[^%\s]+%%/', $text, $match );
		$unknown = array_values( array_unique( $match[0] ) );
		return [
			'template' => $unknown ? null : $text,
			'unknown'  => $unknown,
		];
	}

	/** The separator Yoast printed; null without Yoast's settings or for a choice it doesn't list. */
	private static function separator(): ?string {
		$yoast = get_option( 'wpseo_titles' );
		$key   = is_array( $yoast ) ? ( $yoast['separator'] ?? null ) : null;
		return is_string( $key ) ? ( self::SEPARATORS[ $key ] ?? null ) : null;
	}

	/**
	 * Whether a stored Heirloom value is unset or still its default.
	 *
	 * @param array<string,mixed> $stored
	 * @param array<string,mixed> $defaults
	 */
	private static function atDefault( array $stored, string $key, array $defaults ): bool {
		return ! array_key_exists( $key, $stored ) || $stored[ $key ] === ( $defaults[ $key ] ?? null );
	}

	/** @return array<string,string> `titles.*` key => its label on the Titles tab. */
	private static function titleLabels(): array {
		return [
			'front'    => __( 'Front page', 'heirloom-seo' ),
			'home'     => __( 'Posts page', 'heirloom-seo' ),
			'post'     => __( 'Posts', 'heirloom-seo' ),
			'page'     => __( 'Pages', 'heirloom-seo' ),
			'term'     => __( 'Category / tag', 'heirloom-seo' ),
			'author'   => __( 'Author', 'heirloom-seo' ),
			'archive'  => __( 'Archives', 'heirloom-seo' ),
			'search'   => __( 'Search', 'heirloom-seo' ),
			'notfound' => __( '404', 'heirloom-seo' ),
		];
	}

	/**
	 * Yoast's site verification codes, by Heirloom's `verification.*` key. Yoast
	 * stores just the code (it strips a pasted meta tag down to its content);
	 * anything else is skipped rather than printed in a meta tag.
	 *
	 * @return array<string,string>
	 */
	public static function verificationCodes(): array {
		$out = [];
		foreach ( self::VERIFICATION as $key => [ $option, $field ] ) {
			$code = self::verificationCode( $option, $field );
			if ( '' !== $code ) {
				$out[ $key ] = $code;
			}
		}
		return $out;
	}

	/** @return string[] Services Yoast has a verification code for that Heirloom cannot print. */
	public static function unsupportedVerification(): array {
		$out = [];
		foreach ( self::VERIFICATION_UNSUPPORTED as $label => $field ) {
			if ( '' !== self::verificationCode( 'wpseo', $field ) ) {
				$out[] = $label;
			}
		}
		return $out;
	}

	private static function verificationCode( string $option, string $field ): string {
		$values = get_option( $option );
		$code   = is_array( $values ) && is_string( $values[ $field ] ?? null ) ? trim( $values[ $field ] ) : '';
		return 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $code ) ? $code : '';
	}

	/**
	 * Whether Yoast's RSS "before" and "after" texts are both empty, so Yoast
	 * added nothing to feed items. Read where Yoast keeps them: `wpseo_titles`
	 * (rssbefore / rssafter, Yoast 7.0 and later), else the `wpseo_rss` option
	 * that Yoast's 7.0 upgrade moved them out of. A text Yoast never stored
	 * has Yoast's default: no "before", and an "after" line much like Heirloom's.
	 */
	public static function rssTextCleared(): bool {
		foreach ( [ 'wpseo_titles', 'wpseo_rss' ] as $name ) {
			$option = get_option( $name );
			if ( is_array( $option ) && ( array_key_exists( 'rssbefore', $option ) || array_key_exists( 'rssafter', $option ) ) ) {
				return self::blank( $option['rssbefore'] ?? '' ) && self::blank( $option['rssafter'] ?? null );
			}
		}
		return false;
	}

	/** An empty or whitespace-only string: Yoast printed nothing visible for it. */
	private static function blank( mixed $text ): bool {
		return is_string( $text ) && '' === trim( $text );
	}

	/** A post's own Yoast title or description in Heirloom's variables (the same as the site-wide formats). */
	protected function translateVars( string $value ): string {
		return strtr( $value, self::TITLE_VARS + [ '%%tag%%' => '%category%' ] );
	}
}
