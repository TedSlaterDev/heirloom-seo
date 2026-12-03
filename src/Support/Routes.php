<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Heirloom's own URLs (the sitemaps, /llms.txt, the IndexNow key file) are
 * routed by rewrite rules that set public query vars. WordPress also reads
 * public query vars from the query string, on any path, and lets them win over
 * the rule's values. So /?heirloom_sitemap=legacy answered the home page with a
 * cacheable 301 to /sitemap.xml, and a page cache that keys pages by path alone
 * (some managed hosts' do) stored that as the home page for every visitor.
 * Hooked to `request` by each module: its vars count only as its rewrite rule
 * set them.
 */
final class Routes {

	/**
	 * @param array<string,mixed> $query_vars The parsed request (WP::parse_request).
	 * @param string[]            $vars       The module's routing query vars.
	 * @return array<string,mixed>
	 */
	public static function fromRewriteOnly( array $query_vars, array $vars ): array {
		// phpcs:ignore WordPress.Security.NonceVerification -- routing: only whether a var came in the request, never its value.
		$sent = array_filter( $vars, static fn( string $var ): bool => isset( $_GET[ $var ] ) || isset( $_POST[ $var ] ) );
		if ( ! $sent || '' === (string) get_option( 'permalink_structure' ) ) {
			return $query_vars; // Plain permalinks: no rewrite rules, the query string is the route.
		}

		$matched = [];
		$wp      = $GLOBALS['wp'] ?? null;
		if ( is_object( $wp ) && isset( $wp->matched_query ) && is_string( $wp->matched_query ) ) {
			parse_str( $wp->matched_query, $matched );
		}

		foreach ( $sent as $var ) {
			if ( isset( $matched[ $var ] ) && is_string( $matched[ $var ] ) ) {
				$query_vars[ $var ] = $matched[ $var ];
			} else {
				unset( $query_vars[ $var ] );
			}
		}
		return $query_vars;
	}
}
