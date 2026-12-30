<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

defined( 'ABSPATH' ) || exit;

/**
 * The models on offer (0.7.46): a built-in list with prices, the provider's own
 * list once refreshed, and which one suits each job. The providers' lists carry
 * no prices, so a model that isn't in PRICES says so instead of guessing from
 * its name.
 */
final class Models {

	/** Jobs that use a model. 'merge' is the one request behind the merge suggestions. */
	public const TASKS = [ 'excerpt', 'alt', 'category', 'merge', 'links' ];

	/** The provider's own list, once refreshed: provider => [ ids, updated ]. Not autoloaded. */
	public const OPTION = 'heirloom_seo_ai_models';

	/** When PRICES was last checked against the providers' price pages. */
	public const PRICES_CHECKED = '2026-12-23';

	/** US dollars per million tokens, in and out, at the standard rate. */
	private const PRICES = [
		'claude-fable-5-2'  => [ 8, 40 ],
		'claude-fable-5-1'  => [ 10, 50 ],
		'claude-fable-5'    => [ 10, 50 ],
		'claude-mythos-5-2' => [ 8, 40 ],
		'claude-mythos-5-1' => [ 10, 50 ],
		'claude-opus-5-6'   => [ 4, 20 ],
		'claude-opus-5-5'   => [ 4, 20 ],
		'claude-opus-5'     => [ 5, 25 ],
		'claude-opus-4-8'   => [ 5, 25 ],
		'claude-opus-4-7'   => [ 5, 25 ],
		'claude-opus-4-6'   => [ 5, 25 ],
		'claude-opus-4-5'   => [ 5, 25 ],
		'claude-sonnet-5-6' => [ 2, 10 ],
		'claude-sonnet-5-5' => [ 2, 10 ],
		'claude-sonnet-5'   => [ 2, 10 ],
		'claude-sonnet-4-6' => [ 3, 15 ],
		'claude-sonnet-4-5' => [ 3, 15 ],
		'claude-haiku-5-5'  => [ 0.1, 0.5 ],
		'claude-haiku-4-5'  => [ 1, 5 ],
		'gpt-6.3-astra'     => [ 8, 40 ],
		'gpt-6.2-astra'     => [ 8, 40 ],
		'gpt-6.2-sol'       => [ 2, 10 ],
		'gpt-6.1-sol'       => [ 2, 10 ],
		'gpt-6.1-terra'     => [ 1, 5 ],
		'gpt-6-astra'       => [ 10, 50 ],
		'gpt-6-sol'         => [ 2, 10 ],
		'gpt-6-luna'        => [ 0.1, 0.5 ],
		'gpt-5.6-sol'       => [ 5, 30 ],
		'gpt-5.6-terra'     => [ 2, 12 ],
		'gpt-5.6-luna'      => [ 0.2, 1.2 ],
		'gpt-5.5'           => [ 5, 30 ],
		'gpt-5.4'           => [ 2.5, 15 ],
		'gpt-5.4-mini'      => [ 0.75, 4.5 ],
		'gpt-5.4-nano'      => [ 0.2, 1.25 ],
		'gpt-5.2'           => [ 1.75, 14 ],
		'gpt-5.1'           => [ 1.25, 10 ],
	];

	/** Offered until the list is refreshed. */
	private const BUILT_IN = [
		'anthropic' => [ 'claude-opus-5-6', 'claude-sonnet-5-6', 'claude-haiku-5-5', 'claude-fable-5-2' ],
		'openai'    => [ 'gpt-6.3-astra', 'gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna' ],
	];

	/**
	 * The best fit per job: short texts by the hundred go to the low-cost model,
	 * and the jobs that weigh many things against each other to a stronger one.
	 */
	private const PICKS = [
		'excerpt'  => [ 'anthropic' => 'claude-haiku-5-5', 'openai' => 'gpt-6-luna' ],
		'alt'      => [ 'anthropic' => 'claude-haiku-5-5', 'openai' => 'gpt-6-luna' ],
		'category' => [ 'anthropic' => 'claude-haiku-5-5', 'openai' => 'gpt-6-luna' ],
		'merge'    => [ 'anthropic' => 'claude-sonnet-5-6', 'openai' => 'gpt-6.2-sol' ],
		'links'    => [ 'anthropic' => 'claude-sonnet-5-6', 'openai' => 'gpt-6.2-sol' ],
	];

	/** About how many tokens one item takes, in and out, for estimates. A merge run's input grows with the list instead. */
	private const TOKENS = [
		'excerpt'  => [ 1900, 250 ],
		'alt'      => [ 1200, 250 ],
		'category' => [ 700, 250 ],
		'merge'    => [ 1000, 4000 ],
		'links'    => [ 4200, 1200 ],
	];

	/** "claude-haiku-4-5-20251001" and "gpt-5.4-2026-03-05" are the dated copies of a model. */
	public static function base( string $model ): string {
		return (string) preg_replace( '/-(?:\d{8}|\d{4}-\d{2}-\d{2})$/', '', $model );
	}

	/** @return array{0:float,1:float}|null */
	public static function price( string $model ): ?array {
		$price = self::PRICES[ self::base( $model ) ] ?? null;
		return $price ? [ (float) $price[0], (float) $price[1] ] : null;
	}

	/** @return string[] what the select offers for a provider. */
	public static function available( string $provider ): array {
		$cache = get_option( self::OPTION, [] );
		$ids   = is_array( $cache ) && is_array( $cache[ $provider ]['ids'] ?? null ) ? array_filter( $cache[ $provider ]['ids'], 'is_string' ) : [];
		return $ids ? array_values( $ids ) : self::BUILT_IN[ $provider ];
	}

	/** Unix time of the last refresh, or 0. */
	public static function refreshedAt( string $provider ): int {
		$cache = get_option( self::OPTION, [] );
		return is_array( $cache ) ? (int) ( $cache[ $provider ]['updated'] ?? 0 ) : 0;
	}

	public static function recommended( string $task, string $provider ): string {
		$pick = self::PICKS[ $task ][ $provider ];
		$ids  = self::available( $provider );
		if ( in_array( $pick, $ids, true ) ) {
			return $pick;
		}
		// The key's list no longer has it: the newest of the same family.
		foreach ( $ids as $id ) {
			if ( self::parse( $id )['family'] === self::parse( $pick )['family'] ) {
				return $id;
			}
		}
		return $ids[0];
	}

	/** Why recommended() picks what it picks, for the Setup tab. */
	public static function reason( string $task ): string {
		return in_array( $task, [ 'merge', 'links' ], true )
			? __( 'This job weighs many things against each other, so a stronger model earns its price.', 'heirloom-seo' )
			: __( 'Short texts in large numbers. The low-cost model does this well.', 'heirloom-seo' );
	}

	/**
	 * What a run costs, about, in US dollars; null when the model's price isn't known.
	 *
	 * @param array{0:float,1:float}|null $price
	 */
	public static function estimate( string $task, int $items, ?array $price ): ?float {
		if ( null === $price ) {
			return null;
		}
		[ $in, $out ] = self::TOKENS[ $task ];
		if ( 'merge' === $task ) { // $items is the number of categories in the one request.
			return ( ( $in + 16 * $items ) * $price[0] + $out * $price[1] ) / 1000000;
		}
		return $items * ( $in * $price[0] + $out * $price[1] ) / 1000000;
	}

	/** The effort to ask for, or '' for a model without the setting. */
	public static function effort( string $model, string $want ): string {
		$m = self::parse( $model );
		if ( str_starts_with( $model, 'claude-' ) ) {
			return $m['version'] >= 406 || ( 'opus' === $m['family'] && 405 === $m['version'] ) ? $want : '';
		}
		return $m['version'] >= 500 ? $want : '';
	}

	/**
	 * Keep what these jobs can use from a provider's list, newest first per
	 * family: no dated copies of a model that is there undated, nothing for
	 * sound, pictures or code, none too old for structured answers.
	 *
	 * @param string[] $ids
	 * @return string[]
	 */
	public static function usable( string $provider, array $ids ): array {
		$found = [];
		foreach ( $ids as $id ) {
			$m = self::parse( $id );
			if ( '' === $m['family'] || $m['version'] < ( 'anthropic' === $provider ? 405 : 500 ) || $provider !== $m['provider'] ) {
				continue;
			}
			$base = self::base( $id );
			// The undated name wins; otherwise the newest dated copy.
			if ( ! isset( $found[ $base ] ) || $id === $base || ( $found[ $base ] !== $base && strcmp( $id, $found[ $base ] ) > 0 ) ) {
				$found[ $base ] = $id;
			}
		}
		$rank = array_flip( [ 'fable', 'mythos', 'opus', 'sonnet', 'haiku', 'astra', 'sol', 'gpt', 'terra', 'mini', 'luna', 'nano' ] );
		uasort(
			$found,
			static function ( string $a, string $b ) use ( $rank ): int {
				$x = self::parse( $a );
				$y = self::parse( $b );
				return [ $y['version'], $rank[ $x['family'] ] ?? 99, $a ] <=> [ $x['version'], $rank[ $y['family'] ] ?? 99, $b ];
			}
		);
		$keep = [];
		$each = [];
		foreach ( $found as $id ) {
			$family          = self::parse( $id )['family'];
			$each[ $family ] = ( $each[ $family ] ?? 0 ) + 1;
			if ( $each[ $family ] <= 3 ) {
				$keep[] = $id;
			}
		}
		return array_slice( $keep, 0, 14 );
	}

	/**
	 * Ask the provider which models this key can use, and remember them.
	 *
	 * @return string[]|\WP_Error the models added since the last refresh.
	 */
	public static function refresh( string $provider, string $key ): array|\WP_Error {
		$ids = Client::listModels( $provider, $key );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$ids = self::usable( $provider, $ids );
		if ( ! $ids ) {
			return new \WP_Error( 'none', __( 'The list has no model these tools can use. The one you had is kept.', 'heirloom-seo' ) );
		}
		$new                = self::refreshedAt( $provider ) > 0 ? array_values( array_diff( $ids, self::available( $provider ) ) ) : [];
		$cache              = get_option( self::OPTION, [] );
		$cache              = is_array( $cache ) ? $cache : [];
		$cache[ $provider ] = [
			'ids'     => $ids,
			'updated' => time(),
		];
		update_option( self::OPTION, $cache, false );
		return $new;
	}

	/**
	 * "claude-opus-5-6" → opus 506, "gpt-6.2-sol" → sol 602, "gpt-5.5" → gpt 505:
	 * two digits for the minor version, so 5.10 comes after 5.9.
	 *
	 * @return array{provider:string,family:string,version:int}
	 */
	private static function parse( string $id ): array {
		$base = self::base( $id );
		if ( preg_match( '/^claude-([a-z]+)-(\d{1,2})(?:-(\d{1,2}))?$/', $base, $m ) ) {
			return [ 'provider' => 'anthropic', 'family' => $m[1], 'version' => 100 * (int) $m[2] + (int) ( $m[3] ?? 0 ) ];
		}
		if ( preg_match( '/^gpt-(\d{1,2})(?:\.(\d{1,2}))?(?:-([a-z]+))?$/', $base, $m )
			&& ! in_array( $m[3] ?? '', [ 'pro', 'codex', 'chat', 'audio', 'realtime', 'image', 'search', 'transcribe', 'tts', 'instruct', 'cyber', 'rosalind' ], true ) ) {
			return [ 'provider' => 'openai', 'family' => $m[3] ?? 'gpt', 'version' => 100 * (int) $m[1] + (int) ( $m[2] ?? 0 ) ];
		}
		return [ 'provider' => '', 'family' => '', 'version' => 0 ];
	}
}
