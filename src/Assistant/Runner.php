<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Puts one item's question to the chosen model and keeps the answer as a draft (0.7.46). */
final class Runner {

	/** What the last ask() cost, in millionths of a dollar. */
	public int $cost = 0;

	public function __construct( private Settings $settings ) {}

	/**
	 * @return array{state:string,note:string}|WP_Error state 'draft', 'nothing' or
	 *                                                  'failed' (this item only); a WP_Error stops the run.
	 */
	public function run( Task $task, int $id ): array|WP_Error {
		$key = $task->key();
		if ( null !== Drafts::get( $key, $id ) ) {
			return [ 'state' => 'draft', 'note' => '' ]; // Written by another tab: not paid for twice.
		}
		$question = $task->question( $id );
		if ( is_string( $question ) ) {
			Drafts::pass( $key, $id, 'nothing' );
			return [ 'state' => 'nothing', 'note' => $question ];
		}
		$answer = $this->ask( $key, $question );
		if ( is_wp_error( $answer ) ) {
			if ( $answer->get_error_data()['fatal'] ?? false ) {
				return $answer;
			}
			// A refusal would come again. A server or network problem may not, so that item stays in line.
			if ( in_array( $answer->get_error_code(), [ 'refused', 'cut', 'unreadable', 'request' ], true ) ) {
				Drafts::pass( $key, $id, 'failed' );
			}
			return [ 'state' => 'failed', 'note' => $answer->get_error_message() ];
		}
		$draft = $task->draft( $id, $answer );
		if ( '' === $draft || [] === $draft ) {
			Drafts::pass( $key, $id, 'nothing' );
			return [ 'state' => 'nothing', 'note' => 'links' === $key ? __( 'No fitting link found.', 'heirloom-seo' ) : __( 'The model had nothing usable.', 'heirloom-seo' ) ];
		}
		Drafts::put( $key, $id, $draft, (string) ( $this->settings->choice( $key )['model'] ?? '' ) );
		return [ 'state' => 'draft', 'note' => '' ];
	}

	/**
	 * @param array<string,mixed> $question
	 * @return array<string,mixed>|WP_Error
	 */
	public function ask( string $task, array $question ): array|WP_Error {
		$choice = $this->settings->choice( $task );
		if ( null === $choice ) {
			return new WP_Error( 'setup', __( 'Add an API key on the Setup tab first.', 'heirloom-seo' ), [ 'fatal' => true ] );
		}
		$answer     = ( new Client( $choice['provider'], $this->settings->key( $choice['provider'] ), $choice['model'] ) )->ask( $question );
		$used       = is_wp_error( $answer ) ? (array) $answer->get_error_data() : $answer;
		$this->cost = Spend::add( $this->settings->price( $choice['model'] ), (int) ( $used['in'] ?? 0 ), (int) ( $used['out'] ?? 0 ) );
		return is_wp_error( $answer ) ? $answer : $answer['data'];
	}
}
