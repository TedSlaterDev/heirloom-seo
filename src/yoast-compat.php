<?php
/**
 * Stand-ins for Yoast SEO's breadcrumb template tag and shortcode (0.7.34), so
 * a theme or a post that still calls them shows Heirloom's trail once Yoast is
 * gone. Many themes call yoast_breadcrumb() without checking it exists: with
 * Yoast deactivated that call stopped the page with a fatal error.
 *
 * Loaded on `setup_theme` (after every plugin, before the theme's
 * functions.php), and only while Yoast SEO is not active. Turn it off with
 * add_filter( 'heirloom_seo_yoast_compat', '__return_false' ) in a plugin.
 *
 * @package OrchardGrove\HeirloomSeo
 */

use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Modules\Breadcrumbs\Breadcrumbs;
use OrchardGrove\HeirloomSeo\Plugin;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'yoast_breadcrumb' ) ) {
	/**
	 * Yoast's yoast_breadcrumb(), printing Heirloom's breadcrumb trail where
	 * Yoast printed its own: with "Theme's Yoast breadcrumbs" ticked (0.7.36,
	 * carried over from Yoast's "Enable breadcrumbs for your theme", or on for a
	 * theme declaring yoast-seo-breadcrumbs support). Under Yoast with that off
	 * the call printed nothing, and the stand-in printed a trail readers had
	 * never seen. Nothing (not even $before / $after) when the trail is empty
	 * (the front page) or breadcrumbs are turned off in Heirloom SEO.
	 *
	 * @param string $before  Markup before the trail, e.g. '<p id="breadcrumbs">'.
	 * @param string $after   Markup after it.
	 * @param bool   $display Print it and return '' (true), or only return it,
	 *                        as Yoast does: a theme that writes
	 *                        `echo yoast_breadcrumb( … )` must not get it twice.
	 */
	function yoast_breadcrumb( $before = '', $after = '', $display = true ): string {
		$options = Plugin::instance()->options();
		$trail   = $options->bool( 'breadcrumbs.theme_call' ) ? heirloom_seo_yoast_trail() : '';
		$html    = '' === $trail ? '' : (string) $before . $trail . (string) $after;
		if ( true === $display ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- render() escapes the trail; $before / $after are the theme's own markup, as in Yoast.
			return '';
		}
		return $html;
	}
}

/**
 * The inline trail both stand-ins print, or '' with breadcrumbs turned off in
 * Heirloom SEO. Yoast's [wpseo_breadcrumb] shortcode ignored its theme switch,
 * so this one ignores "Theme's Yoast breadcrumbs" too.
 *
 * @internal
 */
function heirloom_seo_yoast_trail(): string {
	$options = Plugin::instance()->options();
	return $options->bool( 'breadcrumbs.enabled' ) ? Breadcrumbs::render( Context::instance(), $options, true ) : '';
}

add_action(
	'init',
	static function (): void {
		if ( ! shortcode_exists( 'wpseo_breadcrumb' ) ) {
			add_shortcode( 'wpseo_breadcrumb', static fn(): string => heirloom_seo_yoast_trail() );
		}
	}
);
