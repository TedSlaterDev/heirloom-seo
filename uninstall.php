<?php
/**
 * Uninstall handler. Only deletes data when the user opted in via the
 * "Delete all plugin data when the plugin is deleted" setting.
 *
 * @package OrchardGrove\HeirloomSeo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$heirloom_seo_option = get_option( 'heirloom_seo', [] );

// The generated /llms.txt is a public serving artifact, not user data — remove it
// regardless of the data-deletion opt-in (deactivation usually handled it already).
// Use the path recorded at write time, but only if it is this site's own path (the
// filter honors a subdirectory docroot): a database copied from another install
// on the same server records that site's path, and its file isn't ours to remove.
$heirloom_seo_llms = get_option( 'heirloom_seo_llms_static_path' );
if ( is_string( $heirloom_seo_llms ) && '' !== $heirloom_seo_llms
	&& apply_filters( 'heirloom_seo/llms_static_path', ABSPATH . 'llms.txt' ) === $heirloom_seo_llms
	&& is_file( $heirloom_seo_llms ) ) {
	@unlink( $heirloom_seo_llms ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
}
delete_option( 'heirloom_seo_llms_static' );
delete_option( 'heirloom_seo_llms_static_path' );
delete_option( 'heirloom_seo_llms_static_failed' );
delete_option( 'heirloom_seo_llms_dirty' );

// Same for the IndexNow {key}.txt verification file — a serving artifact, not user data.
// Same own-path check; the filename is the key.
$heirloom_seo_indexnow = get_option( 'heirloom_seo_indexnow_static_path' );
$heirloom_seo_key      = is_string( $heirloom_seo_indexnow ) ? basename( $heirloom_seo_indexnow, '.txt' ) : '';
if ( preg_match( '/^[A-Za-z0-9\-]{8,128}$/', $heirloom_seo_key )
	&& apply_filters( 'heirloom_seo/indexnow_static_path', ABSPATH . $heirloom_seo_key . '.txt', $heirloom_seo_key ) === $heirloom_seo_indexnow
	&& is_file( $heirloom_seo_indexnow ) ) {
	@unlink( $heirloom_seo_indexnow ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
}
delete_option( 'heirloom_seo_indexnow_static' );
delete_option( 'heirloom_seo_indexnow_static_path' );
delete_option( 'heirloom_seo_indexnow_static_failed' );
delete_option( 'heirloom_seo_sitemap_lastmod' );
// Where a stopped import would resume: run state, not user data.
delete_option( 'heirloom_seo_import_state' );

// Remembered share-image URL lookups (Images::CACHE_PREFIX, "hseo_u2i_") are a
// cache, not user data — clear them regardless of the opt-in. With a persistent
// object cache they live there instead and simply expire.
global $wpdb;
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_hseo_u2i_' ) . '%', $wpdb->esc_like( '_transient_timeout_hseo_u2i_' ) . '%' ) ); // phpcs:ignore WordPress.DB

// The AI tools' API keys (0.7.46) are credentials: they go with the plugin
// either way, and so do the tools' own settings, model lists, unsaved drafts
// and running notes. What the owner approved stays in their posts.
foreach ( [ 'heirloom_seo_ai', 'heirloom_seo_ai_models', 'heirloom_seo_ai_log', 'heirloom_seo_ai_merges' ] as $heirloom_seo_name ) {
	delete_option( $heirloom_seo_name );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'heirloom_seo_ai_spent_' ) . '%' ) ); // phpcs:ignore WordPress.DB
foreach ( [ $wpdb->postmeta, $wpdb->termmeta ] as $heirloom_seo_table ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$heirloom_seo_table} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( '_heirloom_seo_ai_draft_' ) . '%', $wpdb->esc_like( '_heirloom_seo_ai_passed_' ) . '%' ) ); // phpcs:ignore WordPress.DB
}

if ( ! is_array( $heirloom_seo_option ) || empty( $heirloom_seo_option['advanced']['delete_data_on_uninstall'] ) ) {
	return;
}

delete_option( 'heirloom_seo' );
delete_option( 'heirloom_seo_needs_flush' );
delete_option( 'heirloom_seo_version' );

global $wpdb;
$heirloom_seo_like = $wpdb->esc_like( '_heirloom_seo_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $heirloom_seo_like ) ); // phpcs:ignore WordPress.DB
// Categories' and tags' own SEO description and noindex flag (0.7.34).
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $heirloom_seo_like ) ); // phpcs:ignore WordPress.DB

// Per-author "hide from search engines" flag (Edit User screen).
delete_metadata( 'user', 0, 'heirloom_seo_noindex', '', true );

$heirloom_seo_uploads = wp_upload_dir();
$heirloom_seo_dir     = trailingslashit( $heirloom_seo_uploads['basedir'] ) . 'heirloom-seo-cache';
if ( is_dir( $heirloom_seo_dir ) ) {
	foreach ( glob( $heirloom_seo_dir . '/*' ) ?: [] as $heirloom_seo_file ) {
		@unlink( $heirloom_seo_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
	}
	@rmdir( $heirloom_seo_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
}
