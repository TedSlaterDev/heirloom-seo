<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Text that holds Heirloom's %variables%: the title formats, and a post's own
 * SEO title and description; and that text as post meta can store it.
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

	/** Whether postmeta (or termmeta) values are stored as utf8 / utf8mb3, which holds no 4-byte characters. */
	private static function metaIsUtf8mb3( string $meta_type ): bool {
		global $wpdb;
		$table = 'term' === $meta_type ? 'termmeta' : 'postmeta';
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col_charset' ) || ! is_string( $wpdb->$table ?? null ) ) {
			return false;
		}
		$charset = $wpdb->get_col_charset( $wpdb->$table, 'meta_value' );
		return 'utf8' === $charset || 'utf8mb3' === $charset;
	}
}
