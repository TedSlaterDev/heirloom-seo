<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Migration;

use OrchardGrove\HeirloomSeo\Support\PrimaryCategory;
use OrchardGrove\HeirloomSeo\Support\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Runs migration in batches. Non-destructive (never deletes source data) and
 * idempotent (skip-existing unless overwrite). The batch model keeps it safe
 * on very large sites — the admin runs it over AJAX, the CLI over a loop.
 */
final class Importer {

	/** @return SourceInterface[] */
	public static function sources(): array {
		return [ new Yoast(), new RankMath(), new Aioseo(), new TheSeoFramework() ];
	}

	public static function source( string $key ): ?SourceInterface {
		foreach ( self::sources() as $source ) {
			if ( $source->key() === $key ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * Sources that actually have data to import.
	 *
	 * @return array<int,array{key:string,label:string,total:int}>
	 */
	public static function available(): array {
		$out = [];
		foreach ( self::sources() as $source ) {
			$total = $source->total();
			if ( $total > 0 ) {
				$out[] = [
					'key'   => $source->key(),
					'label' => $source->label(),
					'total' => $total,
				];
			}
		}
		return $out;
	}

	/** Where a stopped import resumes (not autoloaded): source key => self::step()'s running totals. */
	public const STATE_OPTION = 'heirloom_seo_import_state';

	/**
	 * Import one batch: the posts after $after_id (0 = from the start).
	 *
	 * @return array{ids:int,imported:int,failed:int,failed_ids:int[],cursor:int} Posts
	 *         seen, posts written, posts whose write the database refused, and
	 *         the last post ID seen (the next batch's $after_id).
	 */
	public function importBatch( SourceInterface $source, int $after_id, int $limit, bool $overwrite, bool $dry_run ): array {
		$ids        = $source->postIdsAfter( $after_id, $limit );
		$imported   = 0;
		$failed_ids = [];
		if ( $ids ) {
			// One query for the batch's meta: mapPost() and the skip-existing check read it.
			update_meta_cache( 'post', $ids );
		}

		foreach ( $ids as $post_id ) {
			$map = $source->mapPost( $post_id );
			if ( ! $map ) {
				continue;
			}

			$touched = false;
			$failed  = false;
			foreach ( $map as $meta_key => $value ) {
				if ( ! $overwrite && '' !== (string) get_post_meta( $post_id, $meta_key, true ) ) {
					continue;
				}
				if ( $dry_run ) {
					$touched = true;
					continue;
				}
				if ( is_bool( $value ) ) {
					if ( ! $value ) {
						continue;
					}
					$write = 1;
				} else {
					$write = self::sanitize( $meta_key, (string) $value );
					if ( '' === $write ) {
						continue;
					}
				}
				if ( self::write( $post_id, $meta_key, $write ) ) {
					$touched = true;
				} else {
					$failed = true;
				}
			}
			if ( $failed ) {
				$failed_ids[] = $post_id;
			} elseif ( $touched ) {
				$imported++;
			}
		}

		return [
			'ids'        => count( $ids ),
			'imported'   => $imported,
			'failed'     => count( $failed_ids ),
			'failed_ids' => $failed_ids,
			'cursor'     => $ids ? (int) end( $ids ) : $after_id,
		];
	}

	/**
	 * One import batch that also records where the run stands, so a run cut
	 * short (a timeout, a closed tab, a killed WP-CLI process) resumes from
	 * the last batch instead of post 1. Totals add up across a run's batches;
	 * the record is dropped when the source has no posts left.
	 *
	 * @return array{ids:int,imported:int,failed:int,failed_ids:int[],cursor:int,done:bool,seen:int,imported_total:int,failed_total:int}
	 */
	public function step( SourceInterface $source, int $after_id, int $limit, bool $overwrite ): array {
		$batch = $this->importBatch( $source, $after_id, $limit, $overwrite, false );
		$state = $after_id > 0 ? self::resumePoint( $source->key() ) : null;
		if ( null === $state || $state['after'] !== $after_id || $state['overwrite'] !== $overwrite ) {
			$state = [ 'after' => $after_id, 'seen' => 0, 'imported' => 0, 'failed' => 0 ];
		}
		$state = [
			'after'     => $batch['cursor'],
			'seen'      => $state['seen'] + $batch['ids'],
			'imported'  => $state['imported'] + $batch['imported'],
			'failed'    => $state['failed'] + $batch['failed'],
			'overwrite' => $overwrite, // A resume keeps the mode (the admin's checkbox is reset by a rescan).
			'time'      => time(),
		];
		$done = $batch['ids'] < $limit;

		$all = get_option( self::STATE_OPTION, [] );
		$all = is_array( $all ) ? $all : [];
		if ( $done ) {
			unset( $all[ $source->key() ] );
		} else {
			$all[ $source->key() ] = $state;
		}
		if ( $all ) {
			update_option( self::STATE_OPTION, $all, false );
		} else {
			delete_option( self::STATE_OPTION );
		}

		return $batch + [
			'done'           => $done,
			'seen'           => $state['seen'],
			'imported_total' => $state['imported'],
			'failed_total'   => $state['failed'],
		];
	}

	/**
	 * Where an unfinished run of this source stopped, or null.
	 *
	 * @return array{after:int,seen:int,imported:int,failed:int,overwrite:bool,time:int}|null
	 */
	public static function resumePoint( string $source_key ): ?array {
		$all   = get_option( self::STATE_OPTION, [] );
		$state = is_array( $all ) ? ( $all[ $source_key ] ?? null ) : null;
		if ( ! is_array( $state ) || (int) ( $state['after'] ?? 0 ) <= 0 ) {
			return null;
		}
		return [
			'after'     => (int) $state['after'],
			'seen'      => (int) ( $state['seen'] ?? 0 ),
			'imported'  => (int) ( $state['imported'] ?? 0 ),
			'failed'    => (int) ( $state['failed'] ?? 0 ),
			'overwrite' => ! empty( $state['overwrite'] ),
			'time'      => (int) ( $state['time'] ?? 0 ),
		];
	}

	/**
	 * Write one value; false when the database refused it. update_post_meta()
	 * is also false when the value is already stored, so a false is checked
	 * against what's there (after the key's registered sanitizer, which can
	 * turn an emoji into an entity on a utf8mb3 table).
	 */
	private static function write( int $post_id, string $meta_key, string|int $value ): bool {
		if ( false !== update_post_meta( $post_id, $meta_key, $value ) ) {
			return true;
		}
		$expected = sanitize_meta( $meta_key, $value, 'post' );
		$expected = is_bool( $expected ) ? ( $expected ? '1' : '' ) : (string) $expected;
		return (string) get_post_meta( $post_id, $meta_key, true ) === $expected;
	}

	private static function sanitize( string $meta_key, string $value ): string {
		if ( '_heirloom_seo_canonical' === $meta_key ) {
			return esc_url_raw( $value );
		}
		if ( '_heirloom_seo_title' === $meta_key || '_heirloom_seo_desc' === $meta_key ) {
			return Text::template( $value ); // Keeps %category% (core's sanitizer turns it into "tegory%").
		}
		if ( PrimaryCategory::META === $meta_key ) {
			$term_id = absint( $value );
			return $term_id > 0 ? (string) $term_id : '';
		}
		return sanitize_text_field( $value );
	}
}
