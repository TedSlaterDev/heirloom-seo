<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

use OrchardGrove\HeirloomSeo\Support\Text;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * One job the AI tools can do (0.7.46): which items need it, what to ask, and
 * how an approved draft is saved and undone. Nothing is saved by a run; it only
 * leaves drafts for the owner to review.
 */
abstract class Task {

	public function __construct( protected Settings $settings ) {}

	/** 'excerpt', 'alt', 'category' or 'links'. */
	abstract public function key(): string;

	/**
	 * Items that need this and have neither a draft nor been passed over.
	 *
	 * @return int[]
	 */
	abstract public function pending( int $limit, string $scope = '' ): array;

	/** How many that is, or null where counting would mean reading every post. */
	abstract public function remaining( string $scope = '' ): ?int;

	/**
	 * What to ask about one item: Client::ask()'s argument. A string says why
	 * there is nothing to ask.
	 *
	 * @return array<string,mixed>|string
	 */
	abstract public function question( int $id ): array|string;

	/**
	 * The draft in an answer, or '' when it holds nothing usable.
	 *
	 * @param array<string,mixed> $answer
	 * @return string|array<int,array<string,mixed>>
	 */
	abstract public function draft( int $id, array $answer ): string|array;

	/**
	 * Save what the owner approved.
	 *
	 * @param string|int[] $value The text as edited, or for links the ones ticked.
	 */
	abstract public function save( int $id, string|array $value ): bool|WP_Error;

	/**
	 * Take back something saved, unless it has been changed since.
	 *
	 * @param array<string,mixed> $entry A Drafts::log() entry.
	 */
	abstract public function undo( array $entry ): bool|WP_Error;

	/** @return array<string,Task> */
	public static function all( Settings $settings ): array {
		return [
			'excerpt'  => new ExcerptTask( $settings ),
			'alt'      => new AltTask( $settings ),
			'category' => new CategoryTask( $settings ),
			'links'    => new LinksTask( $settings ),
		];
	}

	/** The site's name and the owner's notes, for the end of every brief. */
	protected function house(): string {
		$out   = "\n\nThe website is called \"" . self::decode( (string) get_bloginfo( 'name' ) ) . '".';
		$notes = $this->settings->notes();
		return '' === $notes ? $out : $out . "\n\nNotes from the website's owner, which win over the rules above:\n" . $notes;
	}

	/**
	 * A schema with one entry per property, all required: what both providers' strict mode takes.
	 *
	 * @param array<string,mixed> $properties
	 * @return array<string,mixed>
	 */
	protected static function schema( array $properties ): array {
		return [
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array_keys( $properties ),
			'additionalProperties' => false,
		];
	}

	protected static function decode( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** An answer as one line of plain text, without the quotation marks models like to put around it. */
	protected static function clean( mixed $text ): string {
		$text = is_string( $text ) ? trim( self::decode( Text::plain( $text ) ) ) : '';
		if ( preg_match( '/^["“](.*)["”]$/su', $text, $m ) && ! preg_match( '/["“”]/u', $m[1] ) ) {
			$text = trim( $m[1] );
		}
		return $text;
	}

	/** What the owner typed or left in a draft's box. */
	protected static function typed( string|array $value ): string {
		return is_string( $value ) ? trim( mb_substr( sanitize_textarea_field( $value ), 0, 1000 ) ) : '';
	}

	protected static function changed(): WP_Error {
		return new WP_Error( 'changed', __( 'It has been changed since, so it was left as it is.', 'heirloom-seo' ) );
	}

	protected static function gone(): WP_Error {
		return new WP_Error( 'gone', __( 'It no longer exists.', 'heirloom-seo' ) );
	}

	protected static function emptyText(): WP_Error {
		return new WP_Error( 'empty', __( 'The text is empty. Write something, or skip it.', 'heirloom-seo' ) );
	}
}
