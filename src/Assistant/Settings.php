<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

defined( 'ABSPATH' ) || exit;

/**
 * The AI tools' own settings (0.7.46): the site owner's API keys, a model per
 * job, their own prices and notes. In an option of its own, not autoloaded and
 * not part of `heirloom_seo`, so the keys are never read on the front end and
 * never end up in a settings export.
 */
final class Settings {

	public const OPTION = 'heirloom_seo_ai';

	/** wp-config.php constants; one that is defined wins over the saved key. */
	private const CONSTANTS = [
		'anthropic' => 'HEIRLOOM_SEO_ANTHROPIC_API_KEY',
		'openai'    => 'HEIRLOOM_SEO_OPENAI_API_KEY',
	];

	/** @var array<string,mixed> */
	private array $data;

	public function __construct() {
		$data       = get_option( self::OPTION, [] );
		$this->data = is_array( $data ) ? $data : [];
	}

	/** @return string[] */
	public static function allProviders(): array {
		return array_keys( self::CONSTANTS );
	}

	public static function providerName( string $provider ): string {
		return 'openai' === $provider ? __( 'ChatGPT (OpenAI)', 'heirloom-seo' ) : __( 'Claude (Anthropic)', 'heirloom-seo' );
	}

	public static function constantName( string $provider ): string {
		return self::CONSTANTS[ $provider ];
	}

	public static function keyIsConstant( string $provider ): bool {
		return defined( self::CONSTANTS[ $provider ] ) && '' !== trim( (string) constant( self::CONSTANTS[ $provider ] ) );
	}

	public function key( string $provider ): string {
		if ( ! isset( self::CONSTANTS[ $provider ] ) ) {
			return '';
		}
		return self::keyIsConstant( $provider )
			? trim( (string) constant( self::CONSTANTS[ $provider ] ) )
			: (string) ( $this->data['keys'][ $provider ] ?? '' );
	}

	/** @return string[] providers with a key. */
	public function providers(): array {
		return array_values( array_filter( self::allProviders(), fn( string $p ): bool => '' !== $this->key( $p ) ) );
	}

	/** The saved choice for a job, "provider:model", or '' for the recommended one. */
	public function savedChoice( string $task ): string {
		$saved = (string) ( $this->data['models'][ $task ] ?? '' );
		return '' !== $saved && in_array( strstr( $saved, ':', true ), $this->providers(), true ) ? $saved : '';
	}

	/**
	 * The model a job runs with: the saved choice, else the recommended one of
	 * the first provider with a key.
	 *
	 * @return array{provider:string,model:string}|null null without a key.
	 */
	public function choice( string $task ): ?array {
		$saved = $this->savedChoice( $task );
		if ( '' !== $saved ) {
			[ $provider, $model ] = explode( ':', $saved, 2 );
			return [ 'provider' => $provider, 'model' => $model ];
		}
		$providers = $this->providers();
		return $providers ? [ 'provider' => $providers[0], 'model' => Models::recommended( $task, $providers[0] ) ] : null;
	}

	/** @return array{0:float,1:float}|null US dollars per million tokens in and out; null when nobody knows. */
	public function price( string $model ): ?array {
		return $this->ownPrice( $model ) ?? Models::price( $model );
	}

	/** @return array{0:float,1:float}|null */
	public function ownPrice( string $model ): ?array {
		$own = $this->data['prices'][ $model ] ?? null;
		return is_array( $own ) && isset( $own[0], $own[1] ) ? [ (float) $own[0], (float) $own[1] ] : null;
	}

	/** What the owner wants every draft to follow. */
	public function notes(): string {
		return (string) ( $this->data['notes'] ?? '' );
	}

	public function linksOn(): bool {
		return ! empty( $this->data['links'] );
	}

	/** Where a category's description goes: 'seo' (search results only) or 'description' (the category's own, which themes may show). */
	public function categoryTarget(): string {
		return 'description' === ( $this->data['category_target'] ?? '' ) ? 'description' : 'seo';
	}

	/**
	 * Save the Setup form. A key field left empty keeps the saved key.
	 *
	 * @param array<string,mixed> $input Unslashed form fields.
	 */
	public function save( array $input ): void {
		$keys = is_array( $this->data['keys'] ?? null ) ? $this->data['keys'] : [];
		foreach ( self::allProviders() as $provider ) {
			$typed = preg_replace( '/\s+/', '', (string) ( $input['keys'][ $provider ] ?? '' ) );
			if ( ! empty( $input['remove'][ $provider ] ) ) {
				unset( $keys[ $provider ] );
			} elseif ( '' !== $typed && preg_match( '/^[\x21-\x7E]{10,400}$/', $typed ) ) {
				$keys[ $provider ] = $typed;
			}
		}

		$models = [];
		foreach ( Models::TASKS as $task ) {
			$choice = (string) ( $input['models'][ $task ] ?? '' );
			if ( preg_match( '/^(anthropic|openai):[A-Za-z0-9._:-]{3,80}$/', $choice ) ) {
				$models[ $task ] = $choice;
			}
		}

		$prices = is_array( $this->data['prices'] ?? null ) ? $this->data['prices'] : [];
		foreach ( (array) ( $input['prices'] ?? [] ) as $model => $pair ) {
			if ( ! preg_match( '/^[A-Za-z0-9._:-]{3,80}$/', (string) $model ) || ! is_array( $pair ) ) {
				continue;
			}
			$in  = str_replace( ',', '.', trim( (string) ( $pair['in'] ?? '' ) ) );
			$out = str_replace( ',', '.', trim( (string) ( $pair['out'] ?? '' ) ) );
			if ( is_numeric( $in ) && is_numeric( $out ) && (float) $in >= 0 && (float) $out >= 0 ) {
				$prices[ (string) $model ] = [ min( 10000.0, (float) $in ), min( 10000.0, (float) $out ) ];
			} else {
				unset( $prices[ (string) $model ] ); // Emptied: back to the built-in price.
			}
		}

		$this->data = [
			'keys'            => $keys,
			'models'          => $models,
			'prices'          => $prices,
			'notes'           => mb_substr( sanitize_textarea_field( (string) ( $input['notes'] ?? '' ) ), 0, 2000 ),
			'links'           => ! empty( $input['links'] ),
			'category_target' => 'description' === ( $input['category_target'] ?? '' ) ? 'description' : 'seo',
		];
		update_option( self::OPTION, $this->data, false );
	}
}
