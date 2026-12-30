<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

defined( 'ABSPATH' ) || exit;

/**
 * Drafts waiting for the owner's review, items passed over, and what was saved
 * (0.7.46). A draft lives in the meta of its own post, image or category, one
 * row each, so runs side by side can't overwrite one another and the draft goes
 * when its post does. The row is deleted once the draft is saved or skipped.
 */
final class Drafts {

	private const DRAFT  = '_heirloom_seo_ai_draft_';
	private const PASSED = '_heirloom_seo_ai_passed_';

	/** The last things saved, for Undo. Not autoloaded. */
	public const LOG     = 'heirloom_seo_ai_log';
	private const LOG_MAX = 500;

	public static function metaType( string $task ): string {
		return 'category' === $task ? 'term' : 'post';
	}

	public static function draftKey( string $task ): string {
		return self::DRAFT . $task;
	}

	public static function passedKey( string $task ): string {
		return self::PASSED . $task;
	}

	/** @param string|array<int,array<string,mixed>> $value */
	public static function put( string $task, int $id, string|array $value, string $model ): void {
		update_metadata(
			self::metaType( $task ),
			$id,
			self::draftKey( $task ),
			wp_slash(
				[
					'value' => $value,
					'model' => $model,
					'time'  => time(),
				]
			)
		);
	}

	/** @return array{value:string|array<int,array<string,mixed>>,model:string,time:int}|null */
	public static function get( string $task, int $id ): ?array {
		$row = get_metadata( self::metaType( $task ), $id, self::draftKey( $task ), true );
		return is_array( $row ) && isset( $row['value'] ) ? $row + [ 'model' => '', 'time' => 0 ] : null;
	}

	public static function drop( string $task, int $id ): void {
		delete_metadata( self::metaType( $task ), $id, self::draftKey( $task ) );
	}

	/** Leave an item out of later runs: 'skipped' by the owner, 'nothing' to suggest, or 'failed'. */
	public static function pass( string $task, int $id, string $why ): void {
		self::drop( $task, $id );
		update_metadata( self::metaType( $task ), $id, self::passedKey( $task ), $why );
	}

	/** Offer everything passed over again. */
	public static function forgetPassed( string $task ): void {
		delete_metadata( self::metaType( $task ), 0, self::passedKey( $task ), '', true );
	}

	/** How many drafts wait for review. */
	public static function waiting( string $task ): int {
		return self::count( $task, self::draftKey( $task ) );
	}

	public static function passed( string $task ): int {
		return self::count( $task, self::passedKey( $task ) );
	}

	private static function count( string $task, string $key ): int {
		global $wpdb;
		$table = 'term' === self::metaType( $task ) ? $wpdb->termmeta : $wpdb->postmeta;
		// phpcs:ignore WordPress.DB -- counted by meta_key, on the AI tools screen only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE meta_key = %s", $key ) );
	}

	/** @return int[] item IDs with a draft, oldest first. */
	public static function page( string $task, int $limit, int $offset = 0 ): array {
		global $wpdb;
		[ $table, $column ] = 'term' === self::metaType( $task ) ? [ $wpdb->termmeta, 'term_id' ] : [ $wpdb->postmeta, 'post_id' ];
		// phpcs:ignore WordPress.DB -- as above.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE meta_key = %s ORDER BY meta_id LIMIT %d OFFSET %d", self::draftKey( $task ), $limit, $offset ) ) );
	}

	// --- What was saved -----------------------------------------------------

	/**
	 * @param array<string,mixed> $extra What Undo needs besides the text.
	 */
	public static function log( string $task, int $id, string $text, array $extra = [] ): void {
		$log = self::entries();
		array_unshift( $log, [ 'key' => substr( md5( $task . $id . microtime() ), 0, 12 ), 'task' => $task, 'id' => $id, 'text' => $text, 'time' => time() ] + $extra );
		update_option( self::LOG, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	/** @return array<int,array<string,mixed>> newest first. */
	public static function entries(): array {
		$log = get_option( self::LOG, [] );
		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : [];
	}

	/** @return array<string,mixed>|null */
	public static function entry( string $key ): ?array {
		foreach ( self::entries() as $entry ) {
			if ( $key === $entry['key'] ) {
				return $entry;
			}
		}
		return null;
	}

	public static function dropEntry( string $key ): void {
		update_option( self::LOG, array_values( array_filter( self::entries(), static fn( array $e ): bool => $key !== $e['key'] ) ), false );
	}
}
