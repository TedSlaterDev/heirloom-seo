<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Heirloom's per-post meta keys, registered on every request (0.7.33). Their
 * sanitize callbacks run on every write: the post box, the importer, WP-CLI,
 * cron, REST and other plugins' update_post_meta() calls. Until 0.7.32 only
 * admin requests registered them, so a write from WP-CLI, cron or a REST route
 * skipped the callbacks (an emoji on a utf8mb3 site was refused silently).
 *
 * Not in the REST API (show_in_rest false). REST requests never registered
 * them before, so nothing used them there; turning it on with this change
 * would have shown every post's SEO fields at /wp/v2/posts (a password-
 * protected post's description and its AI opt-out too), and the block editor,
 * which sends the whole meta object back when any plugin's field changes,
 * would have written an empty row for each key. Writes need edit_post.
 */
final class PostMeta {

	/** Fields that may hold %variables%: sanitized without core's %xx strip (Text::template). */
	public const TEMPLATE_FIELDS = [ '_heirloom_seo_title', '_heirloom_seo_desc' ];

	public static function register(): void {
		$schema = [
			'_heirloom_seo_title'       => 'string',
			'_heirloom_seo_desc'        => 'string',
			'_heirloom_seo_canonical'   => 'string',
			'_heirloom_seo_og_image'    => 'string',
			'_heirloom_seo_schema_type' => 'string',
			'_heirloom_seo_noindex'     => 'boolean',
			'_heirloom_seo_nofollow'    => 'boolean',
			'_heirloom_seo_ai_exclude'  => 'boolean',
		];

		foreach ( $schema as $key => $type ) {
			register_post_meta(
				'',
				$key,
				[
					'type'              => $type,
					'single'            => true,
					'show_in_rest'      => false,
					'auth_callback'     => static fn( $allowed, $meta_key, $object_id ) => current_user_can( 'edit_post', (int) $object_id ),
					'sanitize_callback' => match ( true ) {
						'boolean' === $type => static fn( $value ) => (bool) $value,
						// Keeps %category%, and an emoji on a utf8mb3 site (Text::storable()).
						in_array( $key, self::TEMPLATE_FIELDS, true ) => static fn( $value ) => Text::storable( Text::template( $value ) ),
						default => 'sanitize_text_field',
					},
				]
			);
		}

		register_post_meta(
			'',
			PrimaryCategory::META,
			[
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => false,
				'auth_callback'     => static fn( $allowed, $meta_key, $object_id ) => current_user_can( 'edit_post', (int) $object_id ),
				'sanitize_callback' => static fn( $value ) => absint( $value ),
			]
		);

		register_post_meta(
			'',
			'_heirloom_seo_jsonld',
			[
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'auth_callback'     => static fn( $allowed, $meta_key, $object_id ) => current_user_can( 'edit_post', (int) $object_id ),
				'sanitize_callback' => static function ( $value ) {
					$decoded = json_decode( (string) $value, true );
					return is_array( $decoded ) ? (string) wp_json_encode( $decoded ) : '';
				},
			]
		);
	}
}
