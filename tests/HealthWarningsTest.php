<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Audit\Audit;
use OrchardGrove\HeirloomSeo\Settings\Options;
use WP_Post;

/** SEO Health's 0.7.46 warnings: www or not, a front page called "Home", and stray pages in the sitemap. */
final class HealthWarningsTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	protected function setUp(): void {
		parent::setUp();
		$this->store = [];
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
	}

	/** @dataProvider hosts */
	public function testTheOtherAddress( string $host, string $expected ): void {
		self::assertSame( $expected, Audit::otherHost( $host ) );
	}

	/** @return array<int,array{0:string,1:string}> */
	public static function hosts(): array {
		return [
			[ 'paper.com', 'www.paper.com' ],
			[ 'www.paper.com', 'paper.com' ],
			[ 'paper.co.uk', 'www.paper.co.uk' ],
			[ 'blog.paper.com', '' ],
			[ 'localhost', '' ],
			[ 'paper.local', '' ],
			[ '127.0.0.1', '' ],
		];
	}

	/** @param mixed $response */
	private function otherAddress( $response ): string {
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://paper.com' . $path );
		Functions\when( 'wp_remote_get' )->alias(
			static function ( $url, $args ) use ( $response ) {
				self::assertSame( [ 'https://www.paper.com/', 0 ], [ $url, $args['redirection'] ] );
				return $response;
			}
		);
		Functions\when( 'is_wp_error' )->alias( static fn( $r ) => is_object( $r ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['code'] );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r ) => $r['to'] ?? '' );
		return ( new \ReflectionMethod( Audit::class, 'otherAddressCheck' ) )->invoke( new Audit( new Options() ) )[0]['status'];
	}

	public function testItWarnsWhenTheOtherAddressDoesNotLeadHere(): void {
		self::assertSame( 'ok', $this->otherAddress( [ 'code' => 301, 'to' => 'https://paper.com/' ] ) );
		self::assertSame( 'warn', $this->otherAddress( [ 'code' => 301, 'to' => 'https://parked.example/' ] ) );
		self::assertSame( 'warn', $this->otherAddress( [ 'code' => 200 ] ) );
		self::assertSame( 'info', $this->otherAddress( [ 'code' => 403 ] ), 'a firewall, perhaps' );
		$error = new class() {
			public function get_error_message(): string {
				return 'Could not resolve host';
			}
		};
		self::assertSame( 'warn', $this->otherAddress( $error ) );
	}

	/** @dataProvider frontTitles */
	public function testAFrontPageCalledHome( string $page, string $own, string $format, bool $expected ): void {
		$this->store = [ 'show_on_front' => 'page', 'page_on_front' => 2, Options::OPTION => [ 'titles' => [ 'front' => $format ] ] ];
		Functions\when( 'get_post' )->justReturn( new WP_Post( [ 'ID' => 2, 'post_title' => $page ] ) );
		Functions\when( 'get_post_meta' )->justReturn( $own );
		self::assertSame( $expected, ( new \ReflectionMethod( Audit::class, 'frontPageIsHome' ) )->invoke( new Audit( new Options() ) ) );
	}

	/** @return array<string,array{0:string,1:string,2:string,3:bool}> */
	public static function frontTitles(): array {
		return [
			'in the format'         => [ 'Home', '', '%title% %sep% %sitename%', true ],
			'its own title'         => [ 'Welcome', 'Home - The Paper', '%sitename%', true ],
			'the format skips it'   => [ 'Home', '', '%sitename% %sep% %tagline%', false ],
			'a word that starts so' => [ 'Home Depot News', '', '%title%', false ],
		];
	}

	/** @dataProvider pages */
	public function testPagesThatLookLikeLeftovers( string $title, string $slug, string $content, string $expected ): void {
		self::assertSame( $expected, Audit::strayReason( $title, $slug, $content ) );
	}

	/** @return array<string,array{0:string,1:string,2:string,3:string}> */
	public static function pages(): array {
		$text = '<p>A page with a proper sentence or two on it.</p>';
		return [
			'test'                  => [ 'Test 2', 'anything', $text, 'test' ],
			'sample page'           => [ 'Sample Page', 'sample-page', $text, 'test' ],
			'about testing'         => [ 'Testing the water in Ohio', 'testing-the-water', $text, '' ],
			'payment'               => [ 'Thanks', 'payment-confirmation', $text, 'payment' ],
			'cart'                  => [ 'Cart', 'cart', '<!-- wp:woocommerce/cart -->', 'payment' ],
			'empty'                 => [ 'About', 'about', '<p>Hi</p>', 'empty' ],
			'only a form'           => [ 'Contact', 'contact', '[contact-form-7 id="3"]', '' ],
			'only a block'          => [ 'Video', 'video', '<!-- wp:video {"id":3} -->', '' ],
			'a page like any other' => [ 'About', 'about', $text, '' ],
		];
	}
}
