<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Modules\Robots;

defined( 'ABSPATH' ) || exit;

/**
 * "Keep bots away from uploaded files" (Robots tab, 0.7.44): rewrites the finished
 * robots.txt so every bot is asked to stay out of the uploads folder.
 *
 * One `User-agent: *` rule isn't enough, because a bot with a group of its own
 * ignores the `*` group (RFC 9309). So the rule goes into every group in the
 * file, and the bots that fetch link previews get a group of their own: under
 * `*` they would obey the rule too, and shared links would lose their image.
 *
 * Stylesheets and scripts stay open. Page builders keep generated CSS in the
 * uploads folder, and Google needs it to see pages as visitors do.
 */
final class UploadsBlock {

	/** Fetch a shared link's title and image. They don't index images. */
	private const LINK_PREVIEWS = [
		'facebookexternalhit',
		'Facebot',
		'Twitterbot',
		'LinkedInBot',
		'Slackbot',
		'Slackbot-LinkExpanding',
		'Slack-ImgProxy',
		'Discordbot',
		'TelegramBot',
		'WhatsApp',
		'redditbot',
	];

	/** Check pages and landing pages for ads, and ignore the `*` group anyway. */
	private const AD_CHECKERS = [ 'mediapartners-google', 'adsbot-google', 'adsbot-google-mobile' ];

	/** The uploads folder's path on this site, as robots.txt wants it: "/wp-content/uploads/". */
	public static function path(): string {
		$url = '' === self::otherHost() ? self::baseUrl() : content_url( 'uploads' );
		$dir = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		return '' === $dir ? '' : '/' . $dir . '/';
	}

	/** The host uploads load from when it isn't this site's: that host's own robots.txt decides there. */
	public static function otherHost(): string {
		$host = static fn( string $url ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		$own  = $host( self::baseUrl() );
		return '' === $own || $host( home_url( '/' ) ) === $own ? '' : (string) wp_parse_url( self::baseUrl(), PHP_URL_HOST );
	}

	private static function baseUrl(): string {
		return (string) ( wp_get_upload_dir()['baseurl'] ?? '' );
	}

	public static function apply( string $robots, string $path ): string {
		if ( '' === $path ) {
			return $robots;
		}
		$lines  = (array) preg_split( '/\r\n|\r|\n/', rtrim( $robots ) );
		$groups = self::groups( $lines );
		$rules  = []; // agent => its rules from every group naming it, as crawlers combine them.
		foreach ( $groups as $group ) {
			foreach ( $group['agents'] as $agent ) {
				$rules[ $agent ] = array_merge( $rules[ $agent ] ?? [], $group['rules'] );
			}
		}

		// Allow first: a few simple parsers stop at the first rule that matches.
		$block    = [ "Allow: {$path}*.css", "Allow: {$path}*.js", "Disallow: {$path}" ];
		$leftover = [];
		foreach ( array_reverse( $groups ) as $group ) { // From the end, so the line numbers stay right.
			$needing = array_filter( $group['agents'], static fn( string $agent ): bool => self::needsRule( $agent, $rules[ $agent ], $path ) );
			if ( ! $needing ) {
				continue;
			}
			if ( array_filter( $group['agents'], [ self::class, 'isExempt' ] ) ) {
				$leftover = array_merge( $leftover, $needing ); // Shares its group with a bot that may load the files.
				continue;
			}
			array_splice( $lines, $group['last'] + 1, 0, $block );
		}
		if ( ! isset( $rules['*'] ) ) {
			$leftover[] = '*';
		}

		$added = [ '', '# Uploaded files blocked via Heirloom SEO, in the groups above too' ];
		if ( $leftover ) {
			array_push( $added, ...self::agentLines( array_unique( $leftover ) ), ...$block, ...[ '' ] );
		}
		if ( ! isset( $rules['googlebot-image'] ) || self::needsRule( 'googlebot-image', $rules['googlebot-image'], $path ) ) {
			array_push( $added, 'User-agent: Googlebot-Image', 'Disallow: /', '' );
		}

		$previews = self::unnamedPreviews( array_keys( $rules ) );
		if ( $previews && ! self::isClosed( $rules['*'] ?? [], $path ) ) {
			// A group of their own takes them out of the `*` group, so its rules come along.
			$inherited = [];
			foreach ( $rules['*'] ?? [] as $rule ) {
				if ( 'disallow' !== $rule['field'] || $path !== rtrim( $rule['value'], '*' ) ) {
					$inherited[ $rule['line'] ] = $rule['line'];
				}
			}
			array_push( $added, '# Link previews may load the share image', ...self::agentLines( $previews ), ...[ "Allow: {$path}" ], ...array_values( $inherited ) );
		}

		return rtrim( implode( "\n", array_merge( $lines, $added ) ) ) . "\n";
	}

	/**
	 * @param string[] $lines
	 * @return array<int,array{agents:string[],last:int,rules:array<int,array{field:string,value:string,line:string}>}>
	 *         `last` = the line number of the group's last User-agent line.
	 */
	private static function groups( array $lines ): array {
		$groups = [];
		$naming = false; // Still in a group's run of User-agent lines.
		foreach ( $lines as $number => $line ) {
			$line = trim( (string) preg_replace( '/#.*$/', '', $line ) );
			if ( ! preg_match( '/^([a-z-]+)\s*:\s*(.*)$/i', $line, $m ) ) {
				continue;
			}
			$field = strtolower( $m[1] );
			if ( 'user-agent' === $field ) {
				if ( ! $naming ) {
					$groups[] = [ 'agents' => [], 'last' => 0, 'rules' => [] ];
					$naming   = true;
				}
				$groups[ count( $groups ) - 1 ]['agents'][] = strtolower( $m[2] );
				$groups[ count( $groups ) - 1 ]['last']     = $number;
			} elseif ( 'sitemap' !== $field && $groups ) { // A Sitemap line belongs to no group.
				$groups[ count( $groups ) - 1 ]['rules'][] = [ 'field' => $field, 'value' => $m[2], 'line' => $line ];
				$naming                                    = false;
			}
		}
		return $groups;
	}

	/** @param array<int,array{field:string,value:string,line:string}> $rules */
	private static function needsRule( string $agent, array $rules, string $path ): bool {
		if ( self::isExempt( $agent ) || self::isClosed( $rules, $path ) ) {
			return false;
		}
		if ( '*' !== $agent ) {
			foreach ( $rules as $rule ) {
				if ( 'allow' === $rule['field'] && $path === rtrim( $rule['value'], '*' ) ) {
					return false; // The site's own rules let this bot in by name.
				}
			}
		}
		return true;
	}

	private static function isExempt( string $agent ): bool {
		return in_array( $agent, self::AD_CHECKERS, true ) || in_array( $agent, array_map( 'strtolower', self::LINK_PREVIEWS ), true );
	}

	/**
	 * Whether these rules already shut the bot out of the whole site, uploads included.
	 *
	 * @param array<int,array{field:string,value:string,line:string}> $rules
	 */
	private static function isClosed( array $rules, string $path ): bool {
		$closed = false;
		foreach ( $rules as $rule ) {
			$value = $rule['value'];
			if ( 'disallow' === $rule['field'] && in_array( $value, [ '/', '/*' ], true ) ) {
				$closed = true;
			} elseif ( 'allow' === $rule['field'] && '' !== $value && ( str_contains( $value, '*' ) || str_starts_with( $path, $value ) || str_starts_with( $value, $path ) ) ) {
				return false; // An Allow that may reach into the folder.
			}
		}
		return $closed;
	}

	/**
	 * The link-preview bots the file doesn't mention: one that has its own rules
	 * ("Slackbot" covers "Slackbot-LinkExpanding" too) keeps them.
	 *
	 * @param string[] $named
	 * @return string[]
	 */
	private static function unnamedPreviews( array $named ): array {
		return array_values( array_filter( self::LINK_PREVIEWS, static function ( string $bot ) use ( $named ): bool {
			foreach ( $named as $agent ) {
				if ( '' !== (string) $agent && str_starts_with( strtolower( $bot ), (string) $agent ) ) {
					return false;
				}
			}
			return true;
		} ) );
	}

	/**
	 * @param string[] $agents
	 * @return string[]
	 */
	private static function agentLines( array $agents ): array {
		return array_values( array_map( static fn( string $agent ): string => 'User-agent: ' . $agent, $agents ) );
	}
}
