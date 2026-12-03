<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Heirloom SEO's own look on its admin screens (Settings, SEO Health): the
 * tomato logo as the heading, the screen's name, the tagline and version,
 * and the admin menu's icon. Colours are the brand's olive #30402A, tomato
 * #CD462B and cream #F7F2E4 (assets/admin/admin.css). Nothing here reaches
 * the site's front end, which stays free of Heirloom CSS and JavaScript.
 */
final class Brand {

	/**
	 * The tomato drawn for small sizes (the brand kit's 16 px master: a
	 * thicker, shorter stem and simpler leaves), fruit then foliage, with the
	 * highlight cut out of the fruit. Grid: viewBox 34 32 448 448.
	 */
	private const TOMATO_SMALL = [
		'M248 187c-30-7-46-22-79-22-78 0-130 55-133 124-4 67 30 130 90 154 38 14 78 6 108-8 13-6 27-4 43 5 57 26 121 7 160-35 41-46 53-111 37-158-18-54-61-83-104-79-39 1-63 23-92 26-12 1-21-2-30-7m-51 15c-69 9-104 47-104 92 0 38 19 70 51 90-26-40-28-73-14-106 12-31 36-55 67-76',
		'M254 180c-26-16-43-26-70-30-38-4-65-21-77-46 39 6 59 5 85 15 24 9 40 24 54 38-3-39 7-71 30-88 14-10 35-11 53-5l-2 23c-20-7-32-1-41 11-10 15-12 32-10 51 24-31 52-42 84-37 28 4 49 4 73-7-17 36-45 56-83 60-33 3-51 8-72 19Z',
	];

	/**
	 * The horizontal logo (assets/admin/logo.svg, viewBox 1231 × 306) is shown
	 * 224 px wide: the brand kit's minimum for the full logo is 220 px, below
	 * which the "SEO" under the name gets too small to read.
	 */
	private const LOGO_W = 224;
	private const LOGO_H = 56;

	/**
	 * The admin menu's icon: the small tomato in the menu's grey; WordPress
	 * repaints the fill for each admin colour scheme and on hover.
	 */
	public static function menuIcon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="34 32 448 448">'
			. '<path fill="#a7aaad" fill-rule="evenodd" d="' . self::TOMATO_SMALL[0] . '"/>'
			. '<path fill="#a7aaad" d="' . self::TOMATO_SMALL[1] . '"/>'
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
