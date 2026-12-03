<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Modules\Breadcrumbs;

use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\ModuleInterface;
use OrchardGrove\HeirloomSeo\PageType;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\PrimaryCategory;
use WP_Post;
use WP_Post_Type;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Breadcrumb trail. The same trail feeds the BreadcrumbList schema and the
 * visible markup (shortcode [heirloom_breadcrumbs] + template tag
 * heirloom_seo_breadcrumbs()). No CSS shipped — the theme styles it.
 */
final class Breadcrumbs implements ModuleInterface {

	public function __construct( private Options $options ) {}

	public function register(): void {
		add_shortcode( 'heirloom_breadcrumbs', [ $this, 'shortcode' ] );
	}

	public function shortcode( mixed $atts = [] ): string {
		return self::render( Context::instance(), $this->options );
	}

	/**
	 * The crumb trail as an ordered list of ['name' => string, 'url' => string].
	 * The final crumb is the current page (its 'url' may be empty).
	 *
	 * @return array<int,array{name:string,url:string}>
	 */
	public static function trail( Context $context, Options $options ): array {
		// An empty home label leaves the home crumb out, as Yoast's empty field did (0.7.36).
		$label  = $options->str( 'breadcrumbs.home_label', 'Home' );
		$crumbs = '' === trim( $label ) ? [] : [
			[
				'name' => $label,
				'url'  => home_url( '/' ),
			],
		];

		if ( $context->isStaticFront() || PageType::Front === $context->type() ) {
			return $crumbs;
		}

		$type   = $context->type();
		$prefix = trim( $options->str( 'breadcrumbs.archive_prefix' ) );

		if ( PageType::Singular === $type && ( $post = $context->post() ) ) {
			$crumbs = array_merge( $crumbs, self::postCrumbs( $post, $options ) );
		} elseif ( PageType::Home === $type ) {
			$page_id = (int) get_option( 'page_for_posts' );
			if ( $page_id ) {
				$crumbs[] = [ 'name' => get_the_title( $page_id ), 'url' => (string) get_permalink( $page_id ) ];
			}
		} elseif ( PageType::Term === $type && ( $term = $context->term() ) ) {
			$crumbs = array_merge( $crumbs, self::termCrumbs( $term ) );
		} elseif ( PageType::Author === $type && ( $user = $context->user() ) ) {
			$crumbs[] = [ 'name' => ( '' === $prefix ? '' : $prefix . ' ' ) . $user->display_name, 'url' => (string) get_author_posts_url( $user->ID ) ];
		} elseif ( PageType::PostTypeArchive === $type ) {
			$object = $context->object();
			if ( $object instanceof WP_Post_Type ) {
				$crumbs[] = [
					'name' => (string) $object->labels->name,
					'url'  => (string) get_post_type_archive_link( $object->name ),
				];
			}
		} elseif ( PageType::Search === $type ) {
			$search = trim( $options->str( 'breadcrumbs.search_prefix' ) );
			/* translators: %s: search query. */
			$name     = '' === $search ? sprintf( __( 'Search results for &ldquo;%s&rdquo;', 'heirloom-seo' ), get_search_query() ) : $search . ' ' . get_search_query();
			$crumbs[] = [ 'name' => $name, 'url' => '' ];
		} elseif ( PageType::Date === $type ) {
			$crumbs[] = [ 'name' => '' === $prefix ? wp_strip_all_tags( get_the_archive_title() ) : $prefix . ' ' . self::dateName(), 'url' => '' ];
		} elseif ( PageType::NotFound === $type ) {
			$label    = trim( $options->str( 'breadcrumbs.notfound_label' ) );
			$crumbs[] = [ 'name' => '' === $label ? __( 'Page not found', 'heirloom-seo' ) : $label, 'url' => '' ];
		}

		/** @var array<int,array{name:string,url:string}> $crumbs */
		return apply_filters( 'heirloom_seo/breadcrumbs/trail', $crumbs, $context );
	}

	public static function render( Context $context, Options $options, bool $inline = false ): string {
		$trail = self::trail( $context, $options );
		// Home alone is no trail; without a home crumb, a top-level page's one
		// crumb is, as Yoast printed it.
		if ( count( $trail ) < ( '' === trim( $options->str( 'breadcrumbs.home_label', 'Home' ) ) ? 1 : 2 ) ) {
			return '';
		}

		$separator = $options->str( 'breadcrumbs.separator', '&raquo;' );
		$last      = count( $trail ) - 1;
		$items     = [];
		// Inline, the last crumb also carries Yoast's class, which themes styled.
		$current = $inline ? 'hseo-breadcrumb-current breadcrumb_last' : 'hseo-breadcrumb-current';

		foreach ( array_values( $trail ) as $i => $crumb ) {
			$name = esc_html( $crumb['name'] );
			if ( $i === $last || '' === $crumb['url'] ) {
				if ( $i === $last && $options->bool( 'breadcrumbs.bold_last' ) ) {
					$name = '<strong>' . $name . '</strong>'; // Inside the span, as Yoast's "Bold the last page".
				}
				$items[] = '<span class="' . $current . '" aria-current="page">' . $name . '</span>';
			} else {
				$items[] = '<a href="' . esc_url( $crumb['url'] ) . '">' . $name . '</a>';
			}
		}

		$glue   = ' <span class="hseo-breadcrumb-sep" aria-hidden="true">' . wp_kses_post( $separator ) . '</span> ';
		$prefix = trim( $options->str( 'breadcrumbs.prefix' ) );
		$prefix = '' === $prefix ? '' : '<span class="hseo-breadcrumb-prefix">' . wp_kses_post( $prefix ) . '</span> ';

		if ( $inline ) {
			// Phrasing content only: Yoast's documented call wraps the trail in a
			// <p>, and a <nav> there ends the paragraph early (the theme's
			// #breadcrumbs styles miss the links).
			return '<span class="hseo-breadcrumbs">' . $prefix . implode( $glue, $items ) . '</span>';
		}
		return '<nav class="hseo-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'heirloom-seo' ) . '">'
			. $prefix . implode( $glue, $items )
			. '</nav>';
	}

	/**
	 * A post's crumbs after Home: a page's parents, or for a post the posts page
	 * (with "Blog page in post trails" and a static front page) and its primary
	 * category (unless "Category in post trails" is off: Yoast's default showed
	 * none), then the post itself.
	 *
	 * @return array<int,array{name:string,url:string}>
	 */
	private static function postCrumbs( WP_Post $post, ?Options $options = null ): array {
		$options = $options ?? new Options();
		$out     = [];

		if ( is_post_type_hierarchical( $post->post_type ) ) {
			foreach ( array_reverse( get_post_ancestors( $post ) ) as $ancestor_id ) {
				$out[] = [ 'name' => get_the_title( $ancestor_id ), 'url' => (string) get_permalink( $ancestor_id ) ];
			}
		} elseif ( 'post' === $post->post_type ) {
			$blog = (int) get_option( 'page_for_posts' );
			if ( $blog > 0 && $options->bool( 'breadcrumbs.blog_page' ) && 'page' === get_option( 'show_on_front' ) && 'publish' === get_post_status( $blog ) ) {
				$out[] = [ 'name' => get_the_title( $blog ), 'url' => (string) get_permalink( $blog ) ];
			}
			// The trail Yoast showed, with its taxonomy for posts set to Category.
			$category = $options->bool( 'breadcrumbs.post_category' ) ? PrimaryCategory::of( $post ) : null;
			if ( $category ) {
				$out = array_merge( $out, self::termCrumbs( $category ) );
			}
		}

		$out[] = [ 'name' => get_the_title( $post ), 'url' => (string) get_permalink( $post ) ];
		return $out;
	}

	/** A date archive's date, as Yoast put it after its archive prefix: "November 20, 2026", "November 2026", "2026". */
	private static function dateName(): string {
		if ( is_day() ) {
			return (string) get_the_date();
		}
		if ( is_month() ) {
			return trim( (string) single_month_title( ' ', false ) );
		}
		if ( is_year() ) {
			return (string) get_the_date( 'Y' );
		}
		return wp_strip_all_tags( get_the_archive_title() );
	}

	/** @return array<int,array{name:string,url:string}> */
	private static function termCrumbs( WP_Term $term ): array {
		$out = [];

		foreach ( array_reverse( get_ancestors( $term->term_id, $term->taxonomy ) ) as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, $term->taxonomy );
			if ( $ancestor instanceof WP_Term ) {
				$link  = get_term_link( $ancestor );
				$out[] = [ 'name' => $ancestor->name, 'url' => is_wp_error( $link ) ? '' : (string) $link ];
			}
		}

		$link  = get_term_link( $term );
		$out[] = [ 'name' => $term->name, 'url' => is_wp_error( $link ) ? '' : (string) $link ];
		return $out;
	}
}
