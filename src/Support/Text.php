<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Support;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Text that holds Heirloom's %variables%: the title formats, and a post's own
 * SEO title and description; that text as post meta can store it; and the
 * plain text of a post (0.7.46), for descriptions.
 */
final class Text {

	/** A private-use character standing in for "%" while core sanitizes the text. */
	private const PERCENT = "\u{E000}";

	/**
	 * sanitize_text_field() for a title or description that may hold variables.
	 * It does everything core's does (strips tags, drops invalid UTF-8, collapses
	 * whitespace) except its last step, which deletes anything shaped like a
	 * percent-encoded byte (%[a-f0-9]{2}): that turned %category% into "tegory%"
	 * and "100%efficient" into "100ficient".
	 */
	public static function template( mixed $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$text = str_replace( self::PERCENT, '', (string) $raw );
		$text = sanitize_text_field( str_replace( '%', self::PERCENT, $text ) );
		return str_replace( self::PERCENT, '%', $text );
	}

	/**
	 * Text as post meta can store it (0.7.32). On a site whose postmeta table is
	 * utf8mb3, wpdb refuses a value holding a 4-byte character (an emoji, say):
	 * the write fails and the old value silently stays, so an editor's new SEO
	 * title never took. Such characters become numeric entities there, as core
	 * does for post titles (wp_encode_emoji(), which covers emoji only). Escaping
	 * on output doesn't encode an entity twice, so the page shows the emoji.
	 */
	public static function storable( string $text, string $meta_type = 'post' ): string {
		if ( 1 !== preg_match( '/[\x{10000}-\x{10FFFF}]/u', $text ) || ! self::metaIsUtf8mb3( $meta_type ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/[\x{10000}-\x{10FFFF}]/u',
			static fn( array $m ): string => '&#x' . dechex( (int) mb_ord( $m[0], 'UTF-8' ) ) . ';',
			$text
		);
	}

	/**
	 * storable()'s entities back to the characters, for an edit field (0.7.33).
	 * esc_textarea() encodes "&" again, so the description box showed
	 * "&#x1f600;" where the editor had typed an emoji. Only entities for
	 * U+10000 and up, the ones storable() writes, are turned back; anything else
	 * stays as stored. A save stores them again the same way.
	 */
	public static function editable( string $text ): string {
		if ( ! str_contains( $text, '&#' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/&#(?:x([0-9a-f]{5,6})|([0-9]{5,7}));/i',
			static function ( array $m ): string {
				$code = '' !== $m[1] ? (int) hexdec( $m[1] ) : (int) $m[2];
				return $code >= 0x10000 && $code <= 0x10FFFF ? (string) mb_chr( $code, 'UTF-8' ) : $m[0];
			},
			$text
		);
	}

	/**
	 * What a post says, for a description (0.7.46): its excerpt, else the first
	 * words of its content. Not get_the_excerpt(): for a post without an excerpt
	 * that runs the content through every plugin on `the_content` and the
	 * excerpt filters, so a share or "follow us" button's label ended up in the
	 * meta description. '' for a password-protected post, whose text is private.
	 */
	public static function fromPost( WP_Post $post, int $words = 55 ): string {
		if ( '' !== (string) $post->post_password ) {
			return '';
		}
		$excerpt = self::plain( (string) $post->post_excerpt );
		if ( '' !== $excerpt ) {
			return $excerpt;
		}
		// As core's own automatic excerpt: no captions, buttons or embeds.
		return wp_trim_words( self::plain( excerpt_remove_blocks( (string) $post->post_content ) ), $words, '…' );
	}

	/**
	 * HTML → one line of text: no tags, shortcodes (registered or left behind by
	 * a plugin since removed) or addresses that stand alone on a line for
	 * WordPress to embed. Entities stay as they are.
	 */
	public static function plain( string $html ): string {
		$text = strip_shortcodes( $html );
		// A line break where a block ends, so "One.</p><p>Two." keeps its space.
		$text = (string) preg_replace( '~</(?:p|div|li|h[1-6]|t[dhr]|d[dt]|blockquote|figure|figcaption|section|article)>|<br\s*/?>~i', "\n", $text );
		$text = wp_strip_all_tags( $text );
		$text = (string) preg_replace( '~^\h*https?://\S+\h*$~mi', '', $text );
		$text = self::dropLeftoverShortcodes( $text );
		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}

	/**
	 * [simpay_payment_receipt], [ad id="3"], [box]…[/box]: shortcodes whose plugin
	 * is gone, which WordPress prints as written. Editors' own brackets ("[sic]",
	 * "[the president]", "[re-elected]") have none of the marks looked for here:
	 * an underscore in the name, an attribute, a closing tag, nothing else in the
	 * text.
	 */
	public static function dropLeftoverShortcodes( string $text ): string {
		if ( ! str_contains( $text, '[' ) ) {
			return $text;
		}
		$text = (string) preg_replace( '~\[/?[a-z][a-z0-9-]*_[a-z0-9_-]*(?:\s[^\[\]]*)?/?\]~i', '', $text );
		$text = (string) preg_replace( '~\[[a-z][\w-]*\s+[\w-]+=[^\[\]]*\]~i', '', $text );
		if ( preg_match_all( '~\[/([a-z][\w-]*)\]~i', $text, $closed ) ) {
			foreach ( array_unique( $closed[1] ) as $name ) {
				$text = (string) preg_replace( '~\[/?' . preg_quote( $name, '~' ) . '\]~i', '', $text );
			}
		}
		return 1 === preg_match( '~^\s*\[[a-z][\w-]*\]\s*$~i', $text ) ? '' : $text;
	}

	/**
	 * Whether a text column stores utf8 / utf8mb3, which holds no 4-byte
	 * characters: postmeta's or termmeta's value, or a post's excerpt.
	 */
	private static function metaIsUtf8mb3( string $meta_type ): bool {
		global $wpdb;
		[ $table, $column ] = match ( $meta_type ) {
			'term'    => [ 'termmeta', 'meta_value' ],
			'excerpt' => [ 'posts', 'post_excerpt' ],
			default   => [ 'postmeta', 'meta_value' ],
		};
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col_charset' ) || ! is_string( $wpdb->$table ?? null ) ) {
			return false;
		}
		$charset = $wpdb->get_col_charset( $wpdb->$table, $column );
		return 'utf8' === $charset || 'utf8mb3' === $charset;
	}
}
