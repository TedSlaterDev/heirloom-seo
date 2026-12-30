<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

defined( 'ABSPATH' ) || exit;

/**
 * Links in a post's HTML (0.7.46): put one on words that are already there,
 * and take it off again. Everything else in the post stays byte for byte as it
 * was. Pure string work, no WordPress.
 */
final class Linker {

	/** Text inside these is never linked: existing links, headings, captions, someone else's words, code. */
	private const CLOSED = [ 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'figcaption', 'figure', 'button', 'script', 'style', 'pre', 'code', 'textarea', 'select', 'svg', 'iframe', 'object', 'table', 'caption' ];

	/** The post with its first linkable mention of the words linked, or null when there is none. */
	public static function insert( string $html, string $words, string $url ): ?string {
		$find = self::pattern( $words );
		if ( null === $find ) {
			return null;
		}
		$parts = self::split( $html );
		foreach ( self::openText( $parts ) as $i ) {
			if ( preg_match( $find, $parts[ $i ], $m, PREG_OFFSET_CAPTURE ) ) {
				$parts[ $i ] = substr( $parts[ $i ], 0, $m[0][1] )
					. '<a href="' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8', false ) . '">' . $m[0][0] . '</a>'
					. substr( $parts[ $i ], $m[0][1] + strlen( $m[0][0] ) );
				return implode( '', $parts );
			}
		}
		return null;
	}

	/** Undo insert(): the same words, linked to the same address, with nothing else on the link. */
	public static function remove( string $html, string $words, string $url ): ?string {
		$find = self::pattern( $words, false );
		if ( null === $find ) {
			return null;
		}
		$open  = preg_quote( '<a href="' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8', false ) . '">', '~' );
		$count = 0;
		$out   = preg_replace( '~' . $open . '(' . $find . ')</a>~u', '$1', $html, 1, $count );
		return $count > 0 && is_string( $out ) ? $out : null;
	}

	/**
	 * The words with a little of what surrounds them, as plain text.
	 *
	 * @return array{0:string,1:string,2:string}|null
	 */
	public static function context( string $html, string $words, int $around = 70 ): ?array {
		$find = self::pattern( $words );
		if ( null === $find ) {
			return null;
		}
		$parts = self::split( $html );
		foreach ( self::openText( $parts ) as $i ) {
			if ( preg_match( $find, $parts[ $i ], $m, PREG_OFFSET_CAPTURE ) ) {
				// The neighbours' text too: a sentence can run on through <em> or a link.
				$before = implode( '', array_filter( array_slice( $parts, max( 0, $i - 6 ), min( 6, $i ) ), self::isText( ... ) ) ) . substr( $parts[ $i ], 0, $m[0][1] );
				$after  = substr( $parts[ $i ], $m[0][1] + strlen( $m[0][0] ) ) . implode( '', array_filter( array_slice( $parts, $i + 1, 6 ), self::isText( ... ) ) );
				$plain  = static fn( string $s ): string => (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$before = $plain( $before );
				$after  = $plain( $after );
				// Cut between words, not inside one.
				if ( mb_strlen( $before ) > $around ) {
					$before = '…' . preg_replace( '/^\S*\s+(?=\S)/u', '', mb_substr( $before, -$around ) );
				}
				if ( mb_strlen( $after ) > $around ) {
					$after = preg_replace( '/(?<=\S)\s+\S*$/u', '', mb_substr( $after, 0, $around ) ) . '…';
				}
				return [ $before, $plain( $m[0][0] ), $after ];
			}
		}
		return null;
	}

	/**
	 * The addresses a post links to on its own site, without scheme, www,
	 * trailing slash, query or fragment. Links to files don't count.
	 *
	 * @return string[]
	 */
	public static function internal( string $html, string $home ): array {
		$host = self::bare( $home );
		if ( ! preg_match_all( '~<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1~is', $html, $m ) ) {
			return [];
		}
		$out = [];
		foreach ( $m[2] as $href ) {
			$href = html_entity_decode( trim( $href ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( str_starts_with( $href, '/' ) && ! str_starts_with( $href, '//' ) ) {
				$href = explode( '/', $host, 2 )[0] . $href;
			}
			$bare = self::bare( $href );
			if ( ( $bare === $host || str_starts_with( $bare, $host . '/' ) ) && ! preg_match( '~\.(?:jpe?g|png|gif|webp|avif|svg|pdf|mp[34]|docx?|xlsx?|zip)$~i', $bare ) ) {
				$out[] = $bare;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function bare( string $url ): string {
		$url = (string) preg_replace( '~^(?:https?:)?//(?:www\.)?~i', '', trim( $url ) );
		return rtrim( (string) preg_replace( '~[?#].*$~s', '', $url ), '/' );
	}

	// ---------------------------------------------------------------------------

	/** @return string[] text, tag, text, tag …; comments (block markup) and shortcodes count as tags. */
	private static function split( string $html ): array {
		return (array) preg_split( '~(<!--.*?-->|<[^>]*>|\[/?[a-zA-Z][^\[\]]*\])~s', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
	}

	private static function isText( string $part ): bool {
		return '' !== $part && '<' !== $part[0] && ! preg_match( '~^\[/?[a-zA-Z][^\[\]]*\]$~', $part );
	}

	/**
	 * Which parts are running text.
	 *
	 * @param string[] $parts
	 * @return int[]
	 */
	private static function openText( array $parts ): array {
		$open  = [];
		$depth = 0;
		foreach ( $parts as $i => $part ) {
			if ( self::isText( $part ) ) {
				if ( 0 === $depth ) {
					$open[] = $i;
				}
			} elseif ( preg_match( '~^[<\[](/?)([a-z][a-z0-9]*)\b~i', $part, $m ) && in_array( strtolower( $m[2] ), self::CLOSED, true ) && ! str_ends_with( $part, '/>' ) ) {
				$depth = max( 0, $depth + ( '/' === $m[1] ? -1 : 1 ) );
			}
		}
		return $open;
	}

	/**
	 * A pattern for words as a person reads them, matching however the post
	 * stores them: straight or curly quotes, entities, any space.
	 */
	private static function pattern( string $words, bool $whole = true ): ?string {
		$words = trim( $words );
		if ( mb_strlen( $words ) < 3 || preg_match( '/[<>\[\]]/', $words ) || ! mb_check_encoding( $words, 'UTF-8' ) ) {
			return null;
		}
		$out = '';
		foreach ( mb_str_split( (string) preg_replace( '/\s+/u', ' ', $words ) ) as $char ) {
			$out .= match ( $char ) {
				' '                => '(?:\s|&nbsp;|&\#160;)+',
				'&'                => '(?:&amp;|&\#0?38;|&)',
				"'", '’', '‘'      => '(?:[\'’‘]|&\#0?39;|&\#821[67];|&[lr]squo;|&apos;)',
				'"', '“', '”'      => '(?:["“”]|&quot;|&\#34;|&\#822[01];|&[lr]dquo;)',
				'-', '–', '—'      => '(?:[-–—]|&\#821[12];|&[mn]dash;)',
				'…'                => '(?:…|\.\.\.|&hellip;|&\#8230;)',
				default            => preg_quote( $char, '~' ),
			};
		}
		return $whole ? '~(?<![\p{L}\p{N}&\#])' . $out . '(?![\p{L}\p{N}])~u' : $out;
	}
}
