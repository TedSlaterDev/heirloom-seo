<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests\Migration;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Audit\Audit;
use OrchardGrove\HeirloomSeo\Cli\Commands;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Tests\TestCase;

require_once dirname( __DIR__ ) . '/Support/WpCli.php';

/**
 * More of Yoast's site settings come over (0.7.34): the home page meta
 * description (with the title formats), noindex for author, date and tag
 * archives (`robots`), the default share image and X username (`social`), and
 * who the structured data says the site represents (`identity`). Switches and
 * Represents replace a Heirloom value still at its default; text fields fill
 * an empty one. First activation carries every group.
 */
final class YoastSiteSettingsTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	/** @var array<int,array<string,string>> user ID => meta */
	private array $usermeta = [];

	private string $userUrl = '';

	protected function setUp(): void {
		parent::setUp();
		$this->store       = [];
		\WP_CLI::$messages = [];
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			function ( $name, $value = '' ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
		$this->usermeta = [];
		$this->userUrl  = '';
		Functions\when( 'get_userdata' )->alias( fn( $id ) => 7 === (int) $id ? (object) [ 'ID' => 7, 'display_name' => 'Pat Doe', 'user_url' => $this->userUrl ] : false );
		Functions\when( 'get_user_meta' )->alias( fn( $id, $key = '', $single = false ) => $this->usermeta[ (int) $id ][ $key ] ?? '' );
		Functions\when( 'esc_url_raw' )->alias( static fn( $url ) => preg_match( '#^https?://#i', (string) $url ) ? (string) $url : '' );
	}

	/** @return array<string,mixed> */
	private function stored( string $section ): array {
		return $this->store[ Options::OPTION ][ $section ] ?? [];
	}

	// --- Home page description ---------------------------------------------------

	public function testTheHomePageDescriptionFillsAnEmptyField(): void {
		$this->store['wpseo_titles'] = [ 'metadesc-home-wpseo' => 'News from %%sitename%% %%sep%% %%sitedesc%%' ];

		self::assertSame( [ 'titles.front_desc' ], Yoast::carryOverSettings( false, [ 'titles' ] ) );
		self::assertSame( 'News from %sitename% %sep% %tagline%', $this->stored( 'titles' )['front_desc'] );
		self::assertSame( [ 'notes' => [ 'Carried over Yoast\'s home page meta description.' ], 'warnings' => [] ], Yoast::carryOverReport( [ 'titles.front_desc' ] ) );

		$this->store[ Options::OPTION ]['titles']['front_desc'] = 'My own.';
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'titles' ] ), 'one written in Heirloom stands' );
	}

	public function testNotWithAStaticFrontPage(): void {
		// Yoast used it only for a latest-posts front page; the page's own
		// description comes over with the post import.
		$this->store['wpseo_titles']  = [ 'metadesc-home-wpseo' => 'Stale text from before the switch.' ];
		$this->store['show_on_front'] = 'page';

		self::assertSame( [], Yoast::carryOverSettings( true, [ 'titles' ] ) );
	}

	public function testOneWithAVariableHeirloomCantPrintIsLeftOutWithAWarning(): void {
		$this->store['wpseo_titles'] = [ 'metadesc-home-wpseo' => 'Best of %%currentyear%%' ];

		self::assertSame( [], Yoast::carryOverSettings( true, [ 'titles' ] ) );
		$warnings = Yoast::carryOverReport( [], true )['warnings'];
		self::assertCount( 1, $warnings );
		self::assertStringContainsString( '(%%currentyear%%)', $warnings[0] );
		self::assertStringContainsString( 'Front page description', $warnings[0] );
	}

	public function testThePreviewShowsIt(): void {
		$this->store['wpseo_titles'] = [ 'metadesc-home-wpseo' => 'Hello.' ];

		self::assertSame( [ [ 'label' => 'Front page description', 'from' => '', 'to' => 'Hello.' ] ], Yoast::titleChanges( [ 'titles.front_desc' ] ) );
	}

	// --- Robots ------------------------------------------------------------------

	public function testArchiveNoindexComesOverWhereHeirloomIsAtItsDefault(): void {
		// Yoast: authors noindex, dates indexed, tags noindex. Heirloom's
		// defaults: authors indexed, dates noindex, tags indexed.
		$this->store['wpseo_titles'] = [ 'noindex-author-wpseo' => true, 'noindex-archive-wpseo' => false, 'noindex-tax-post_tag' => true ];

		self::assertSame( [ 'robots.noindex_author', 'robots.noindex_date', 'robots.noindex_tag' ], Yoast::carryOverSettings( false, [ 'robots' ] ) );
		self::assertSame( [ 'noindex_author' => true, 'noindex_date' => false, 'noindex_tag' => true ], $this->stored( 'robots' ) );
		self::assertSame(
			[
				'Now hidden from search engines (noindex), as under Yoast: author archives, tag archives.',
				'Search engines may now index these, as under Yoast: date archives.',
			],
			Yoast::carryOverReport( [ 'robots.noindex_author', 'robots.noindex_date', 'robots.noindex_tag' ] )['notes']
		);
	}

	public function testAnArchiveSettingChangedInHeirloomStands(): void {
		$this->store['wpseo_titles']    = [ 'noindex-author-wpseo' => true, 'noindex-tax-post_tag' => true ];
		$this->store[ Options::OPTION ] = [ 'robots' => [ 'noindex_author' => false, 'noindex_tag' => true ] ];
		// noindex_author is stored at its default (a tab save stores every field): no choice recorded.
		self::assertSame( [ 'robots.noindex_author' ], Yoast::carryOverSettings( true, [ 'robots' ] ) );

		$this->store[ Options::OPTION ] = [ 'robots' => [ 'noindex_date' => false ] ];
		$this->store['wpseo_titles']    = [ 'noindex-archive-wpseo' => true ];
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'robots' ] ), 'dates turned indexable in Heirloom: stays' );
	}

	public function testDisabledArchivesComeOverAsNoindexWithAWord(): void {
		$this->store['wpseo_titles'] = [ 'disable-author' => true, 'noindex-author-wpseo' => false, 'noindex-tax-category' => true ];

		self::assertSame( [ 'robots.noindex_author' ], Yoast::carryOverSettings( true, [ 'robots' ] ) );
		$warnings = Yoast::carryOverReport( [], true )['warnings'];
		self::assertStringContainsString( 'Yoast had turned off author archives', $warnings[0] );
		self::assertStringContainsString( 'tick “Hide this archive from search engines” on each category', $warnings[1] );
	}

	public function testNothingForSwitchesYoastNeverStored(): void {
		$this->store['wpseo_titles'] = [ 'title-post' => '%%title%%' ];

		self::assertSame( [], Yoast::carryOverSettings( true, [ 'robots', 'social', 'identity' ] ) );
	}

	// --- Social ------------------------------------------------------------------

	public function testShareImageAndXUsernameFillEmptyFields(): void {
		$this->store['wpseo_social'] = [ 'og_default_image' => 'https://example.com/share.png', 'twitter_site' => 'oursite' ];

		self::assertSame( [ 'social.default_image', 'social.twitter_site' ], Yoast::carryOverSettings( false, [ 'social' ] ) );
		self::assertSame( [ 'default_image' => 'https://example.com/share.png', 'twitter_site' => '@oursite' ], $this->stored( 'social' ) );
		self::assertSame( [ 'Carried over Yoast\'s social settings: Default share image, X / Twitter username.' ], Yoast::carryOverReport( [ 'social.default_image', 'social.twitter_site' ] )['notes'] );

		$this->store['wpseo_social']    = [ 'og_default_image' => 'https://example.com/other.png', 'twitter_site' => 'other' ];
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'social' ] ), 'filled now: stays' );
	}

	public function testAProfileUrlOrJunkInXUsername(): void {
		$this->store['wpseo_social'] = [ 'twitter_site' => 'https://x.com/our_site', 'og_default_image' => 'javascript:alert(1)' ];
		self::assertSame( [ 'social.twitter_site' ], Yoast::carryOverSettings( false, [ 'social' ] ) );
		self::assertSame( [ 'twitter_site' => '@our_site' ], $this->stored( 'social' ) );

		$this->store                 = [];
		$this->store['wpseo_social'] = [ 'twitter_site' => 'not a handle!' ];
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'social' ] ) );
	}

	// --- Identity ----------------------------------------------------------------

	public function testAnOrganizationsNameLogoAndProfiles(): void {
		$this->store['wpseo_titles'] = [ 'company_or_person' => 'company', 'company_name' => 'Acme News', 'company_logo' => 'https://example.com/logo.png' ];
		$this->store['wpseo_social'] = [
			'facebook_site'     => 'https://facebook.com/acme',
			'twitter_site'      => 'acme',
			'other_social_urls' => [ 'https://youtube.com/@acme', 'https://facebook.com/acme', 'ftp://nope' ],
		];

		self::assertSame( [ 'schema.org_name', 'schema.org_logo', 'schema.sameas' ], Yoast::carryOverSettings( false, [ 'identity' ] ), 'Represents: already Organization' );
		self::assertSame(
			[
				'org_name' => 'Acme News',
				'org_logo' => 'https://example.com/logo.png',
				'sameas'   => "https://facebook.com/acme\nhttps://x.com/acme\nhttps://youtube.com/@acme",
			],
			$this->stored( 'schema' )
		);
		self::assertSame( [], $this->stored( 'social' ), 'the identity group leaves social alone' );
	}

	public function testAPersonWithTheirUser(): void {
		$this->store['wpseo_titles'] = [ 'company_or_person' => 'person', 'company_or_person_user_id' => 7, 'company_name' => 'Ignored' ];

		self::assertSame( [ 'schema.site_represents', 'schema.person_id' ], Yoast::carryOverSettings( false, [ 'identity' ] ) );
		self::assertSame( [ 'site_represents' => 'person', 'person_id' => 7 ], $this->stored( 'schema' ) );
		self::assertSame(
			[
				[ 'label' => 'Site represents', 'from' => 'Person', 'to' => 'Person' ],
				[ 'label' => 'Person', 'from' => 'Pat Doe', 'to' => 'Pat Doe' ],
			],
			Yoast::settingChanges( [ 'schema.site_represents', 'schema.person_id' ] ),
			'(after the carry-over both sides match)'
		);
	}

	public function testAPersonsProfilesBecomeTheSiteSameAs(): void {
		// Yoast's Person node listed the user's Website and social profile
		// fields; Heirloom's Person node reads only the site-wide list.
		$this->store['wpseo_titles'] = [ 'company_or_person' => 'person', 'company_or_person_user_id' => 7 ];
		$this->userUrl               = 'https://patdoe.example';
		$this->usermeta[7]           = [
			'facebook'  => 'https://facebook.com/patdoe',
			'twitter'   => 'patdoe',
			'linkedin'  => 'javascript:alert(1)',
			'wikipedia' => 'https://en.wikipedia.org/wiki/Pat_Doe',
		];

		self::assertSame( [ 'schema.site_represents', 'schema.person_id', 'schema.sameas' ], Yoast::carryOverSettings( false, [ 'identity' ] ) );
		self::assertSame( "https://patdoe.example\nhttps://facebook.com/patdoe\nhttps://x.com/patdoe\nhttps://en.wikipedia.org/wiki/Pat_Doe", $this->stored( 'schema' )['sameas'] );

		$this->store[ Options::OPTION ]['schema']['sameas'] = 'https://mine.example';
		self::assertSame( [], Yoast::carryOverSettings( true, [ 'identity' ] ), 'a list written in Heirloom stands' );
	}

	public function testAPersonWithoutAUserChangesNothing(): void {
		$this->store['wpseo_titles'] = [ 'company_or_person' => 'person', 'company_or_person_user_id' => 99 ];

		self::assertSame( [], Yoast::carryOverSettings( true, [ 'identity' ] ) );
	}

	public function testALocalBusinessStaysOne(): void {
		$this->store['wpseo_titles']    = [ 'company_or_person' => 'person', 'company_or_person_user_id' => 7 ];
		$this->store[ Options::OPTION ] = [ 'schema' => [ 'site_represents' => 'localbusiness', 'person_id' => 0 ] ];

		self::assertSame( [ 'schema.person_id' ], Yoast::carryOverSettings( true, [ 'identity' ] ) );
	}

	public function testThePreviewDescribesEachChange(): void {
		$this->store['wpseo_titles'] = [ 'noindex-author-wpseo' => true, 'company_or_person' => 'company', 'company_name' => 'Acme' ];

		self::assertSame(
			[
				[ 'label' => 'Author archives', 'from' => 'index', 'to' => 'noindex' ],
				[ 'label' => 'Organization name', 'from' => '', 'to' => 'Acme' ],
			],
			Yoast::settingChanges( Yoast::carryOverSettings( true ) )
		);
	}

	// --- Groups, activation, WP-CLI, SEO Health -----------------------------------

	public function testGroupsAndFirstActivation(): void {
		self::assertSame( 'identity', Yoast::groupOf( 'schema.org_name' ) );
		self::assertSame( 'robots', Yoast::groupOf( 'robots.noindex_tag' ) );
		self::assertSame( 'titles', Yoast::groupOf( 'titles.front_desc' ) );

		$this->store['wpseo_titles'] = [ 'noindex-author-wpseo' => true, 'company_or_person' => 'company', 'company_name' => 'Acme' ];
		$this->store['wpseo_social'] = [ 'twitter_site' => 'acme' ];
		self::assertSame( [ 'robots' => [ 'robots.noindex_author' ], 'social' => [ 'social.twitter_site' ], 'identity' => [ 'schema.org_name', 'schema.sameas' ] ], Yoast::pending() );

		Yoast::carryOverSettings(); // What the first activation runs.
		self::assertTrue( ( new Options() )->bool( 'robots.noindex_author' ) );
		self::assertSame( '@acme', ( new Options() )->str( 'social.twitter_site' ) );
		self::assertSame( [], Yoast::pending() );
	}

	public function testWpCliTakesTheNewGroups(): void {
		$this->store['wpseo_titles'] = [ 'noindex-tax-post_tag' => true ];
		$GLOBALS['wpdb']             = null;

		( new Commands() )->import( [ 'yoast' ], [ 'settings-only' => '', 'only' => 'robots,social,identity' ] );

		self::assertTrue( $this->stored( 'robots' )['noindex_tag'] );
		unset( $GLOBALS['wpdb'] );
	}

	public function testSeoHealthWarnsWhileArchiveNoindexDiffers(): void {
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_upload_dir' )->justReturn( [ 'basedir' => sys_get_temp_dir() . '/hseo-none' ] );
		Functions\when( 'wp_is_writable' )->justReturn( true );
		Functions\when( 'get_term_by' )->justReturn( false );
		$this->store['blog_public']  = '1';
		$this->store['wpseo_titles'] = [ 'noindex-tax-post_tag' => true ];

		$row = array_values( array_filter( ( new Audit( new Options() ) )->configChecks(), static fn( array $c ): bool => 'Archive indexing' === $c['label'] ) );
		self::assertCount( 1, $row );
		self::assertSame( 'warn', $row[0]['status'] );
		self::assertStringContainsString( 'noindex settings for tag archives differ', $row[0]['detail'] );

		// Keeping Heirloom's value is a choice too: once the Robots tab is saved, only a note.
		$this->store[ Options::OPTION ] = [ 'robots' => [ 'noindex_tag' => false, 'noindex_author' => false ] ];
		$row                            = array_values( array_filter( ( new Audit( new Options() ) )->configChecks(), static fn( array $c ): bool => 'Archive indexing' === $c['label'] ) );
		self::assertSame( 'info', $row[0]['status'] );

		Yoast::carryOverSettings( false, [ 'robots' ] );
		$row = array_filter( ( new Audit( new Options() ) )->configChecks(), static fn( array $c ): bool => 'Archive indexing' === $c['label'] );
		self::assertSame( [], $row );
	}
}
