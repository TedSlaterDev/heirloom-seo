<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Heirloom SEO's own look on its admin screens (Settings, SEO Health): the
 * tomato logo as the heading, the screen's name, the tagline and version,
 * and the admin menu's icon. Colours are the brand's Ink #172D27, Tomato
 * #C33820 and Paper #F9F6ED (assets/admin/admin.css). Nothing here reaches
 * the site's front end, which stays free of Heirloom CSS and JavaScript.
 */
final class Brand {

	/**
	 * The tomato drawn for small sizes (the brand kit's Icons/admin.svg:
	 * heavier braces and a simpler stem), fruit then foliage. The braces and
	 * the seed between them are holes in the fruit. Grid: viewBox 0 0 128 128.
	 */
	private const TOMATO_SMALL = [
		'M64 47 C50 39 33 33 22 43 C5 46 -1 63 4 82 Q6 94 15 99 Q22 112 36 112 Q47 120 64 118 Q81 120 92 112 Q106 112 113 99 Q122 94 124 82 C129 63 123 46 106 43 C95 33 78 39 64 47ZM52 52 Q30 49 28 65 Q26 73 18 74 L18 82 Q26 83 28 91 Q30 107 52 105 L52 99 Q41 99 41 90 Q40 81 32 78 Q40 75 41 66 Q41 57 52 58ZM76 52Q98 49 100 65Q102 73 110 74V82Q102 83 100 91Q98 107 76 105V99Q87 99 87 90Q88 81 96 78Q88 75 87 66Q87 57 76 58V52ZM73 59 Q50 72 51 87 C53 105 75 102 77 86 Q78 74 73 59Z',
		'M64 36 C51 29 27 34 17 12 C34 20 45 11 57 23 C59 9 71 0 89 6 L86 15 C76 12 69 18 69 24 C78 16 97 20 110 10 C104 28 86 29 64 36Z',
	];

	/**
	 * The horizontal logo (assets/admin/logo.svg, viewBox 661 × 122), shown at
	 * 224 px wide: the brand kit asks for 224–240 px.
	 */
	private const LOGO_W = 224;
	private const LOGO_H = 41;

	/**
	 * The admin menu's icon: the small tomato in the menu's grey; WordPress
	 * repaints the fill for each admin colour scheme and on hover.
	 */
	public static function menuIcon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128">'
			. '<path fill="#a7aaad" fill-rule="evenodd" d="' . self::TOMATO_SMALL[0] . '"/>'
			. '<path fill="#a7aaad" fill-rule="evenodd" d="' . self::TOMATO_SMALL[1] . '"/>'
			. '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- how WordPress takes an SVG menu icon.
	}

	/**
	 * The top of a screen, in place of its <h1>: the logo and the screen's
	 * name as the heading ("Heirloom SEO Settings"), the tagline under them,
	 * the version on the right.
	 */
	public static function header( string $screen, string $tagline ): void {
		?>
		<div class="hseo-header">
			<div class="hseo-brand">
				<h1 class="hseo-title"><img class="hseo-logo" src="<?php echo esc_url( HEIRLOOM_SEO_URL . 'assets/admin/logo.svg?ver=' . HEIRLOOM_SEO_VERSION ); ?>" width="<?php echo (int) self::LOGO_W; ?>" height="<?php echo (int) self::LOGO_H; ?>" alt="<?php esc_attr_e( 'Heirloom SEO', 'heirloom-seo' ); ?>"> <span class="hseo-screen"><?php echo esc_html( $screen ); ?></span></h1>
				<p class="hseo-tagline"><?php echo esc_html( $tagline ); ?></p>
			</div>
			<span class="hseo-version">v<?php echo esc_html( HEIRLOOM_SEO_VERSION ); ?></span>
		</div>
		<hr class="wp-header-end" />
		<?php
	}
}
