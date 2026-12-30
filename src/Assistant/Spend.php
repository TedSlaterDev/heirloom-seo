<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

defined( 'ABSPATH' ) || exit;

/**
 * About what the AI tools have cost this month (0.7.46), from the token counts
 * the providers return. One number per month, added to in a single statement:
 * three requests run side by side, and reading then writing would lose some.
 */
final class Spend {

	public const PREFIX = 'heirloom_seo_ai_spent_';

	/**
	 * @param array{0:float,1:float}|null $price
	 * @return int millionths of a dollar; 0 when the price isn't known.
	 */
	public static function add( ?array $price, int $in, int $out ): int {
		$micros = null === $price ? 0 : (int) round( $in * $price[0] + $out * $price[1] );
		if ( $micros < 1 ) {
			return 0;
		}
		global $wpdb;
		$name = self::PREFIX . gmdate( 'Y_m' );
		add_option( $name, '0', '', false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic; the cached copy is dropped right after.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s", $micros, $name ) );
		wp_cache_delete( $name, 'options' );
		return $micros;
	}

	/** US dollars this calendar month (UTC). */
	public static function thisMonth(): float {
		return (float) get_option( self::PREFIX . gmdate( 'Y_m' ), 0 ) / 1000000;
	}

	/** "$1.20", "$0.03", "less than $0.01". */
	public static function format( float $dollars ): string {
		if ( $dollars > 0 && $dollars < 0.01 ) {
			return __( 'less than $0.01', 'heirloom-seo' );
		}
		return '$' . number_format_i18n( $dollars, 2 );
	}
}
