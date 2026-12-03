<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests\Migration;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Cli\Commands;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Tests\TestCase;

require_once dirname( __DIR__ ) . '/Support/WpCli.php';

/**
 * Yoast's breadcrumb settings come over (0.7.36, the `breadcrumbs` group):
 * whether the theme's yoast_breadcrumb() printed, the texts, the blog page,
 * bold last and the taxonomy for posts. Switches, the home label and the
 * separator replace a Heirloom value still at its default; other texts fill
 * an empty field. Only with Yoast's settings in the database.
 */
final class YoastBreadcrumbSettingsTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	private bool $support = false;

	/**
	 * A real Yoast site's stored breadcrumb settings (Yoast 28): its theme
	 * switch off, Yoast's own texts, the blog page on, no taxonomy for posts.
	 */
	private const STORED = [
		'breadcrumbs-sep'               => '»',
		'breadcrumbs-home'              => 'Home',
		'breadcrumbs-enable'            => false,
		'breadcrumbs-prefix'            => '',
		'breadcrumbs-404crumb'          => 'Error 404: Page not found',
		'breadcrumbs-boldlast'          => false,
		'breadcrumbs-searchprefix'      => 'You searched for',
		'breadcrumbs-archiveprefix'     => 'Archives for',
		'breadcrumbs-display-blog-page' => true,
		'post_types-post-maintax'       => 0,
	];

	protected function setUp(): void {
		parent::setUp();
		$this->store       = [];
		$this->support     = false;
		\WP_CLI::$messages = [];
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'current_theme_supports' )->alias( fn( $feature ) => 'yoast-seo-breadcrumbs' === $feature && $this->support );
		// As WordPress: tags go, the rest is trimmed.
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( strip_tags( (string) $s ) ) );
	}

	/** @return array<string,mixed> */
	private function stored(): array {
		return $this->store[ Options::OPTION ]['breadcrumbs'] ?? [];
	}

	public function testARealSitesSettingsComeOverWhereTheyChangeTheTrail(): void {
		$this->store['wpseo_titles'] = self::STORED;

		// Not the separator ("»" prints as Heirloom's "&raquo;"), the home label
		// (the same), the theme switch or bold last (off in both), or an empty prefix.
		$changed = [ 'breadcrumbs.archive_prefix', 'breadcrumbs.search_prefix', 'breadcrumbs.notfound_label', 'breadcrumbs.blog_page', 'breadcrumbs.post_category' ];
		self::assertSame( $changed, Yoast::carryOverSettings( false, [ 'breadcrumbs' ] ) );
		self::assertSame(
			[ 'archive_prefix' => 'Archives for', 'search_prefix' => 'You searched for', 'notfound_label' => 'Error 404: Page not found', 'blog_page' => true, 'post_category' => false ],
			$this->stored()
		);
		self::assertSame(
			[ 'Carried over Yoast\'s breadcrumb settings: Archive prefix, Search prefix, 404 page crumb, Blog page in post trails, Category in post trails.' ],
			Yoast::carryOverReport( $changed )['notes']
		);
		self::assertSame( [], Yoast::carryOverReport( [], true )['warnings'] );
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ), 'nothing left' );
	}

	public function testTheThemesCallPrintsWhereYoastsDid(): void {
		$this->store['wpseo_titles'] = [ 'breadcrumbs-enable' => true ];
		self::assertSame( [ 'breadcrumbs.theme_call' ], Yoast::carryOverSettings( false, [ 'breadcrumbs' ] ) );
		self::assertTrue( ( new Options() )->bool( 'breadcrumbs.theme_call' ) );

		unset( $this->store[ Options::OPTION ] );
		$this->store['wpseo_titles'] = [ 'breadcrumbs-enable' => 'on' ];
		self::assertSame( [ 'breadcrumbs.theme_call' ], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ), 'an older Yoast\'s "on"' );

		// A theme declaring support had Yoast's trail whatever the switch.
		$this->support               = true;
		$this->store['wpseo_titles'] = [ 'breadcrumbs-enable' => false ];
		self::assertSame( [ 'breadcrumbs.theme_call' ], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ) );
		$this->store['wpseo_titles'] = [ 'title-post' => '%%title%%' ];
		self::assertSame( [ 'breadcrumbs.theme_call' ], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ), 'switch never stored' );

		unset( $this->store['wpseo_titles'] );
		self::assertSame( [], Yoast::carryOverSettings( true ), 'a site that never had Yoast: its theme\'s call stays off' );

		$this->support               = false;
		$this->store['wpseo_titles'] = [ 'title-post' => '%%title%%' ];
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ), 'nothing Yoast stored' );
	}

	public function testTheHomeLabelAndSeparatorReplaceOnlyHeirloomsDefaults(): void {
		$this->store['wpseo_titles'] = [ 'breadcrumbs-sep' => '<i class="icon-next"></i>', 'breadcrumbs-home' => 'Start' ];
		self::assertSame( [ 'breadcrumbs.home_label', 'breadcrumbs.separator' ], Yoast::carryOverSettings( false, [ 'breadcrumbs' ] ) );
		self::assertSame( [ 'home_label' => 'Start', 'separator' => '<i class="icon-next"></i>' ], $this->stored(), 'an icon separator keeps its HTML' );

		$this->store[ Options::OPTION ] = [ 'breadcrumbs' => [ 'home_label' => 'Home', 'separator' => '/' ] ];
		self::assertSame( [ 'breadcrumbs.home_label' ], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ), 'a separator edited in Heirloom stands; a stored default is no choice' );

		// Yoast's empty home field: no home crumb.
		unset( $this->store[ Options::OPTION ] );
		$this->store['wpseo_titles'] = [ 'breadcrumbs-home' => '' ];
		self::assertSame( [ 'breadcrumbs.home_label' ], Yoast::carryOverSettings( false, [ 'breadcrumbs' ] ) );
		self::assertSame( '', ( new Options() )->str( 'breadcrumbs.home_label', 'Home' ) );
		self::assertSame( [], Yoast::pending(), 'an empty home label, once carried, isn\'t offered again' );
	}

	public function testTextsFillOnlyEmptyFields(): void {
		$this->store['wpseo_titles']    = [ 'breadcrumbs-prefix' => 'You are here:', 'breadcrumbs-archiveprefix' => 'Archives for' ];
		$this->store[ Options::OPTION ] = [ 'breadcrumbs' => [ 'archive_prefix' => 'Filed under' ] ];

		self::assertSame( [ 'breadcrumbs.prefix' ], Yoast::carryOverSettings( false, [ 'breadcrumbs' ] ) );
		self::assertSame( [ 'archive_prefix' => 'Filed under', 'prefix' => 'You are here:' ], $this->stored() );
	}

	public function testACrumbTextYoastWroteAsHtmlOnlyIsLeftOutWithAWord(): void {
		$this->store['wpseo_titles'] = [ 'breadcrumbs-home' => '<i class="fa fa-home"></i>', 'breadcrumbs-404crumb' => '<b>404</b>' ];

		self::assertSame( [ 'breadcrumbs.notfound_label' ], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ), 'the 404 text keeps its words, not its tags' );
		$warnings = Yoast::carryOverReport( [], true )['warnings'];
		self::assertCount( 1, $warnings );
		self::assertStringContainsString( 'HTML only', $warnings[0] );
		self::assertStringEndsWith( 'aren’t carried over: Home label. Set them under Advanced.', $warnings[0] );

		$this->store[ Options::OPTION ] = [ 'breadcrumbs' => [ 'home_label' => 'Front' ] ];
		self::assertSame( [], Yoast::carryOverReport( [], true )['warnings'], 'set in Heirloom: nothing to say' );
	}

	public function testATaxonomyForPostsHeirloomCantShowIsAWarning(): void {
		Functions\when( 'get_taxonomy' )->alias( static fn( $name ) => 'post_tag' === $name ? (object) [ 'labels' => (object) [ 'singular_name' => 'Tag' ] ] : false );

		$this->store['wpseo_titles'] = [ 'post_types-post-maintax' => 'post_tag' ];
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ) );
		$warnings = Yoast::carryOverReport( [], true )['warnings'];
		self::assertCount( 1, $warnings );
		self::assertStringStartsWith( 'Yoast’s breadcrumbs showed a post’s Tag.', $warnings[0] );

		$this->store['wpseo_titles'] = [ 'post_types-post-maintax' => 'category' ];
		self::assertSame( [ [], [] ], [ Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ), Yoast::carryOverReport( [], true )['warnings'] ], 'Category: Heirloom\'s default' );

		$this->store['wpseo_titles'] = [ 'post_types-post-maintax' => '0' ];
		self::assertSame( [ 'breadcrumbs.post_category' ], Yoast::carryOverSettings( true, [ 'breadcrumbs' ] ) );
	}

	public function testThePreviewAndTheGroup(): void {
		$this->store['wpseo_titles'] = [ 'breadcrumbs-enable' => true, 'breadcrumbs-sep' => '›', 'breadcrumbs-boldlast' => true ];

		self::assertSame( [ 'breadcrumbs' => [ 'breadcrumbs.theme_call', 'breadcrumbs.separator', 'breadcrumbs.bold_last' ] ], Yoast::pending() );
		self::assertSame(
			[
				[ 'label' => 'Theme’s Yoast breadcrumbs', 'from' => 'off', 'to' => 'on' ],
				[ 'label' => 'Separator', 'from' => '&raquo;', 'to' => '›' ],
				[ 'label' => 'Bold last crumb', 'from' => 'off', 'to' => 'on' ],
			],
			Yoast::settingChanges( Yoast::carryOverSettings( true ) )
		);
		self::assertSame( 'breadcrumb settings', Yoast::groupLabels()['breadcrumbs'] );
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'titles', 'robots', 'social', 'identity' ] ), 'only with its own box ticked' );

		Yoast::carryOverSettings(); // What the first activation runs.
		self::assertSame( [], Yoast::pending() );
	}

	public function testWpCliTakesTheGroup(): void {
		$this->store['wpseo_titles'] = [ 'breadcrumbs-boldlast' => true ];
		$GLOBALS['wpdb']             = null;

		( new Commands() )->import( [ 'yoast' ], [ 'settings-only' => '', 'only' => 'breadcrumbs' ] );

		self::assertTrue( $this->stored()['bold_last'] );
		unset( $GLOBALS['wpdb'] );
	}
}
