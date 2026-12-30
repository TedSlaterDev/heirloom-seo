<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

use OrchardGrove\HeirloomSeo\Support\Text;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * The AI tools screen's list rows (0.7.46), printed with the page and sent back
 * one at a time while a run goes on.
 */
final class Rows {

	public static function title( string $task, int $id ): string {
		if ( 'category' === $task ) {
			$term = get_term( $id, 'category' );
			return $term instanceof WP_Term ? self::plain( $term->name ) : '#' . $id;
		}
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return '#' . $id;
		}
		$title = self::plain( $post->post_title );
		return '' !== $title ? $title : '#' . $id;
	}

	/** One draft to review, or '' when its post, picture or category is gone. */
	public static function draft( string $task, int $id ): string {
		$draft = Drafts::get( $task, $id );
		$item  = 'category' === $task ? get_term( $id, 'category' ) : get_post( $id );
		if ( null === $draft || ! ( $item instanceof WP_Post || $item instanceof WP_Term ) || ( $item instanceof WP_Post && 'trash' === $item->post_status ) ) {
			return '';
		}
		$title = self::title( $task, $id );
		$field = 'hseo-draft-' . $task . '-' . $id;

		$html  = '<li class="hseo-draft" data-id="' . $id . '">';
		$html .= '<div class="hseo-draft-head">';
		if ( 'alt' === $task ) {
			$html .= wp_get_attachment_image( $id, 'medium', false, [ 'class' => 'hseo-draft-thumb', 'alt' => '', 'loading' => 'lazy' ] );
		}
		$html .= '<div><strong><a href="' . esc_url( self::editUrl( $task, $id ) ) . '" target="_blank">' . esc_html( $title ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'heirloom-seo' ) . '</span></a></strong>';
		$html .= '<span class="hseo-draft-meta">' . esc_html( self::about( $task, $item ) ) . '</span></div></div>';

		if ( 'links' === $task ) {
			$html .= self::links( $item, (array) $draft['value'], $title );
		} else {
			$text  = Text::editable( (string) $draft['value'] );
			$html .= '<div class="hseo-draft-body"><label class="screen-reader-text" for="' . esc_attr( $field ) . '">' . esc_html(
				/* translators: %s: the title of a post, picture or category. */
				sprintf( __( 'Draft for %s', 'heirloom-seo' ), $title )
			) . '</label>';
			$html .= '<textarea id="' . esc_attr( $field ) . '" rows="3" maxlength="1000">' . esc_textarea( $text ) . '</textarea>';
			$html .= '<span class="hseo-draft-count" aria-hidden="true">' . esc_html( self::characters( mb_strlen( $text ) ) ) . '</span></div>';
		}

		$html .= '<div class="hseo-draft-actions">';
		$html .= '<button type="button" class="button hseo-draft-save" aria-label="' . esc_attr(
			/* translators: %s: the title of a post, picture or category. */
			sprintf( __( 'Save the draft for %s', 'heirloom-seo' ), $title )
		) . '">' . esc_html__( 'Save', 'heirloom-seo' ) . '</button> ';
		$html .= '<button type="button" class="button-link hseo-draft-skip" aria-label="' . esc_attr(
			/* translators: %s: the title of a post, picture or category. */
			sprintf( __( 'Skip the draft for %s', 'heirloom-seo' ), $title )
		) . '">' . esc_html__( 'Skip', 'heirloom-seo' ) . '</button>';
		return $html . '<span class="hseo-draft-note" role="status"></span></div></li>';
	}

	/** @param array<int,array<string,mixed>> $links */
	private static function links( WP_Post|WP_Term $post, array $links, string $title ): string {
		$html = '<fieldset class="hseo-draft-body"><legend class="screen-reader-text">' . esc_html(
			/* translators: %s: the title of a post. */
			sprintf( __( 'Links for %s', 'heirloom-seo' ), $title )
		) . '</legend>';
		foreach ( $links as $i => $link ) {
			$words   = (string) $link['words'];
			$context = $post instanceof WP_Post ? Linker::context( $post->post_content, $words ) : null;
			$html   .= '<div class="hseo-draft-link"><label><input type="checkbox" value="' . (int) $i . '"' . ( $context ? ' checked' : ' disabled data-off' ) . '> <span>';
			$html   .= $context
				? esc_html( $context[0] ) . '<mark>' . esc_html( $context[1] ) . '</mark>' . esc_html( $context[2] )
				: '<mark>' . esc_html( $words ) . '</mark> ' . esc_html__( '(no longer in the post)', 'heirloom-seo' );
			$html   .= '</span></label><span class="hseo-draft-meta">' . esc_html__( 'Links to', 'heirloom-seo' ) . ' <a href="' . esc_url( (string) get_permalink( (int) $link['id'] ) ) . '" target="_blank">' . esc_html( self::title( 'links', (int) $link['id'] ) ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'heirloom-seo' ) . '</span></a>, '
				. esc_html( (string) get_the_date( '', (int) $link['id'] ) ) . '. ' . esc_html( Text::editable( (string) ( $link['why'] ?? '' ) ) ) . '</span></div>';
		}
		return $html . '</fieldset>';
	}

	/** The merge suggestions: '' before the first run. */
	public static function merges(): string {
		$last = Merges::last();
		if ( null === $last ) {
			return '';
		}
		/* translators: %s: a length of time, such as "5 minutes". */
		$when = '<p class="description">' . esc_html( sprintf( __( 'Suggested %s ago.', 'heirloom-seo' ), human_time_diff( (int) $last['time'] ) ) ) . '</p>';
		$rows = '';
		foreach ( $last['groups'] as $group ) {
			$keep  = get_term( (int) $group['keep'], 'category' );
			$merge = array_filter( array_map( static fn( $id ) => get_term( (int) $id, 'category' ), $group['merge'] ), static fn( $t ): bool => $t instanceof WP_Term );
			if ( ! $keep instanceof WP_Term || ! $merge ) {
				continue; // Merged or deleted since.
			}
			$rows .= '<li class="hseo-merge" data-id="' . (int) $keep->term_id . '"><div class="hseo-merge-names">'
				. implode( ', ', array_map( self::category( ... ), $merge ) )
				. ' <span class="hseo-merge-into">' . esc_html__( 'into', 'heirloom-seo' ) . '</span> <strong>' . self::category( $keep ) . '</strong></div>'
				. '<span class="hseo-draft-meta">' . esc_html( $group['why'] ) . '</span>'
				. '<button type="button" class="button-link hseo-merge-dismiss" aria-label="' . esc_attr(
					/* translators: %s: a category's name. */
					sprintf( __( 'Dismiss the suggestion for %s', 'heirloom-seo' ), self::plain( $keep->name ) )
				) . '">' . esc_html__( 'Dismiss', 'heirloom-seo' ) . '</button></li>';
		}
		return '' === $rows
			? '<p>' . esc_html__( 'No suggestions left. Your categories don’t obviously overlap.', 'heirloom-seo' ) . '</p>' . $when
			: '<ul class="hseo-merges">' . $rows . '</ul>' . $when;
	}

	private static function category( WP_Term $term ): string {
		return '<a href="' . esc_url( admin_url( 'edit.php?category_name=' . rawurlencode( $term->slug ) ) ) . '" target="_blank">' . esc_html( self::plain( $term->name ) ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'heirloom-seo' ) . '</span></a> <span class="hseo-merge-count">('
			. esc_html(
				/* translators: %s: number of posts. */
				sprintf( _n( '%s post', '%s posts', (int) $term->count, 'heirloom-seo' ), number_format_i18n( (int) $term->count ) )
			) . ')</span>';
	}

	public static function characters( int $count ): string {
		/* translators: %d: number of characters. */
		return sprintf( _n( '%d character', '%d characters', $count, 'heirloom-seo' ), $count );
	}

	public static function editUrl( string $task, int $id ): string {
		return 'category' === $task
			? admin_url( 'term.php?taxonomy=category&tag_ID=' . $id )
			: admin_url( 'post.php?action=edit&post=' . $id );
	}

	private static function about( string $task, WP_Post|WP_Term $item ): string {
		if ( $item instanceof WP_Term ) {
			/* translators: %s: number of posts. */
			return sprintf( _n( '%s post', '%s posts', (int) $item->count, 'heirloom-seo' ), number_format_i18n( (int) $item->count ) );
		}
		return 'alt' === $task ? basename( (string) get_attached_file( $item->ID ) ) : (string) get_the_date( '', $item );
	}

	private static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
