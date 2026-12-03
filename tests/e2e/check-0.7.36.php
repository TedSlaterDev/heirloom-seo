<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.36 (Yoast's breadcrumb settings carried over, the theme's
// yoast_breadcrumb() printing only where Yoast's did) against real WordPress +
// MySQL 8.4, through WP-CLI only. ONLY against the throwaway site from
// tests/e2e/setup.sh: it creates posts, pages and a user, and overwrites options.
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.36.php | grep -E '^(PASS|FAIL|INFO|E2E)'
// Ends with "E2E ALL PASS" or "E2E FAILED".
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Modules\Breadcrumbs\Breadcrumbs;
use OrchardGrove\HeirloomSeo\Plugin;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

function e2e_at( array $query ): void {
	$GLOBALS['wp']->main( $query );
	Context::reset();
	( new ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null ); // Options re-read.
}

/** @return string[] the current page's crumb names */
function e2e_names(): array {
	return array_column( Breadcrumbs::trail( Context::instance(), Plugin::instance()->options() ), 'name' );
}

function e2e_theme_call(): string {
	if ( have_posts() ) {
		the_post();
	}
	$html = yoast_breadcrumb( '<p id="breadcrumbs">', '</p>', false );
	wp_reset_postdata();
	return $html;
}

function e2e_run(): void {
	wp_set_current_user( 1 );
	update_option( 'heirloom_seo', [] );
	update_option( 'date_format', 'F j, Y' );
	foreach ( [ 'wpseo', 'wpseo_titles', 'wpseo_social' ] as $name ) {
		delete_option( $name ); // Left by an earlier check script.
	}

	// A static front page and a posts page; a post in News; an author.
	$front  = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Front 736' ] );
	$blog   = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Blog 736' ] );
	$news   = wp_insert_term( 'News 736', 'category' );
	$author = wp_insert_user( [ 'user_login' => 'pat736', 'user_pass' => wp_generate_password(), 'display_name' => 'Pat Doe', 'role' => 'author' ] );
	$post   = wp_insert_post( [ 'post_status' => 'publish', 'post_title' => 'Hello 736', 'post_author' => $author, 'post_category' => [ $news['term_id'] ], 'post_date' => '2026-11-20 10:00:00' ] );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $front );
	update_option( 'page_for_posts', $blog );

	// --- the theme's call is off by default -------------------------------------
	e2e_at( [ 'p' => $post ] );
	e2e_check( 'default: the theme\'s yoast_breadcrumb() prints nothing', '' === e2e_theme_call() );
	e2e_check( 'default: Heirloom\'s trail as before', [ 'Home', 'News 736', 'Hello 736' ] === e2e_names(), wp_json_encode( e2e_names() ) );

	// --- a Yoast site's breadcrumb settings ---------------------------------------
	update_option(
		'wpseo_titles',
		[
			'breadcrumbs-enable'            => true,
			'breadcrumbs-sep'               => '›',
			'breadcrumbs-home'              => 'Start',
			'breadcrumbs-prefix'            => 'You are <em>here</em>:',
			'breadcrumbs-archiveprefix'     => 'Archives for',
			'breadcrumbs-searchprefix'      => 'You searched for',
			'breadcrumbs-404crumb'          => 'Error 404: Page not found',
			'breadcrumbs-boldlast'          => true,
			'breadcrumbs-display-blog-page' => true,
			'post_types-post-maintax'       => 0,
		]
	);
	$pending = Yoast::pending()['breadcrumbs'] ?? [];
	e2e_check( 'the Tools box lists the breadcrumbs group', 10 === count( $pending ), wp_json_encode( $pending ) );
	Yoast::carryOverSettings( false, [ 'breadcrumbs' ] );
	$o = ( new Options() )->raw()['breadcrumbs'] ?? [];
	e2e_check(
		'carried over, through the real sanitizers',
		[ true, 'Start', '›', 'You are <em>here</em>:', true, true, false ] === [ $o['theme_call'] ?? null, $o['home_label'] ?? null, $o['separator'] ?? null, $o['prefix'] ?? null, $o['bold_last'] ?? null, $o['blog_page'] ?? null, $o['post_category'] ?? null ],
		wp_json_encode( $o )
	);
	e2e_check( 'nothing left pending', [] === Yoast::pending(), wp_json_encode( Yoast::pending() ) );

	e2e_at( [ 'p' => $post ] );
	e2e_check( 'a post: Start » Blog » post, no category (Yoast\'s None)', [ 'Start', 'Blog 736', 'Hello 736' ] === e2e_names(), wp_json_encode( e2e_names() ) );
	$html = e2e_theme_call();
	e2e_check(
		'the theme\'s call prints it, with the prefix, separator and bold last',
		str_starts_with( $html, '<p id="breadcrumbs"><span class="hseo-breadcrumbs"><span class="hseo-breadcrumb-prefix">You are <em>here</em>:</span> <a href="' )
			&& str_contains( $html, '<span class="hseo-breadcrumb-sep" aria-hidden="true">›</span>' )
			&& str_contains( $html, '<strong>Hello 736</strong></span></span></p>' ),
		$html
	);

	e2e_at( [ 'author' => $author ] );
	e2e_check( 'an author archive', 'Archives for Pat Doe' === ( e2e_names()[1] ?? '' ), wp_json_encode( e2e_names() ) );
	e2e_at( [ 'year' => 2026, 'monthnum' => 11 ] );
	e2e_check( 'a month archive: the bare date, as Yoast', 'Archives for November 2026' === ( e2e_names()[1] ?? '' ), wp_json_encode( e2e_names() ) );
	e2e_at( [ 'year' => 2026, 'monthnum' => 11, 'day' => 20 ] );
	e2e_check( 'a day archive', 'Archives for November 20, 2026' === ( e2e_names()[1] ?? '' ), wp_json_encode( e2e_names() ) );
	e2e_at( [ 'year' => 2026 ] );
	e2e_check( 'a year archive', 'Archives for 2026' === ( e2e_names()[1] ?? '' ), wp_json_encode( e2e_names() ) );
	e2e_at( [ 's' => 'cats' ] );
	e2e_check( 'a search', 'You searched for cats' === ( e2e_names()[1] ?? '' ), wp_json_encode( e2e_names() ) );
	e2e_at( [ 'p' => 99999999 ] );
	e2e_check( 'a 404', 'Error 404: Page not found' === ( e2e_names()[1] ?? '' ), wp_json_encode( e2e_names() ) );

	// --- the shortcode ignores the theme switch; the master switch stops both ---
	$o                              = get_option( 'heirloom_seo' );
	$o['breadcrumbs']['theme_call'] = false;
	update_option( 'heirloom_seo', $o );
	wp_update_post( [ 'ID' => $post, 'post_content' => 'Before. [wpseo_breadcrumb] After.' ] );
	e2e_at( [ 'p' => $post ] );
	e2e_check( 'theme switch off: the theme\'s call prints nothing', '' === e2e_theme_call() );
	e2e_at( [ 'p' => $post ] );
	the_post();
	$content = apply_filters( 'the_content', get_the_content() );
	wp_reset_postdata();
	e2e_check( '…while a post\'s [wpseo_breadcrumb] still shows it', str_contains( $content, '<span class="hseo-breadcrumbs">' ), $content );

	// --- the Advanced tab's sanitizer --------------------------------------------
	$clean = ( new SettingsPage( new Options() ) )->sanitize(
		[
			'breadcrumbs' => [
				'separator'  => '<i class="icon-next"></i><script>x()</script>',
				'prefix'     => 'Here: <b>now</b>',
				'home_label' => '<i class="fa fa-home"></i> Home',
			],
		]
	);
	e2e_check(
		'separator and prefix keep safe HTML; the home label is plain',
		[ '<i class="icon-next"></i>x()', 'Here: <b>now</b>', 'Home' ] === [ $clean['breadcrumbs']['separator'] ?? null, $clean['breadcrumbs']['prefix'] ?? null, $clean['breadcrumbs']['home_label'] ?? null ],
		wp_json_encode( $clean['breadcrumbs'] ?? null )
	);

	// --- a theme declaring support; an icon-only home text ------------------------
	update_option( 'heirloom_seo', [] );
	update_option( 'wpseo_titles', [ 'breadcrumbs-enable' => false, 'breadcrumbs-home' => '<i class="fa fa-home"></i>' ] );
	add_theme_support( 'yoast-seo-breadcrumbs' );
	e2e_check( 'a theme with yoast-seo-breadcrumbs support: its call comes on', [ 'breadcrumbs.theme_call' ] === ( Yoast::pending()['breadcrumbs'] ?? [] ), wp_json_encode( Yoast::pending() ) );
	remove_theme_support( 'yoast-seo-breadcrumbs' );
	e2e_check( 'without it, Yoast\'s switch (off) decides', [] === ( Yoast::pending()['breadcrumbs'] ?? [] ), wp_json_encode( Yoast::pending() ) );
	$warnings = Yoast::carryOverReport( [], true )['warnings'];
	e2e_check( 'an icon-only home text is left out, with a word', 1 === count( array_filter( $warnings, static fn( $w ) => str_contains( $w, 'HTML only' ) && str_contains( $w, 'Home label' ) ) ), wp_json_encode( $warnings ) );

	// --- an empty home text: no home crumb ---------------------------------------
	update_option( 'wpseo_titles', [ 'breadcrumbs-home' => '' ] );
	Yoast::carryOverSettings( false, [ 'breadcrumbs' ] );
	e2e_at( [ 'p' => $post ] );
	e2e_check( 'Yoast\'s empty home text: no home crumb', [ 'News 736', 'Hello 736' ] === e2e_names(), wp_json_encode( e2e_names() ) );
	e2e_at( [ 'page_id' => $blog ] );
	$nav = Breadcrumbs::render( Context::instance(), Plugin::instance()->options() );
	e2e_check( '…and a top-level page\'s one crumb still prints', str_contains( $nav, 'aria-current="page">Blog 736</span></nav>' ) && ! str_contains( $nav, '<a href=""' ), $nav );

	// Clean up what this script created.
	update_option( 'show_on_front', 'posts' );
	delete_option( 'page_on_front' );
	delete_option( 'page_for_posts' );
	delete_option( 'wpseo_titles' );
	update_option( 'heirloom_seo', [] );
	foreach ( [ $post, $front, $blog ] as $id ) {
		wp_delete_post( $id, true );
	}
	wp_delete_term( $news['term_id'], 'category' );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $author );

	echo ( $GLOBALS['e2e_fails'] ?? 0 ) ? "E2E FAILED\n" : "E2E ALL PASS\n";
}

e2e_run();
