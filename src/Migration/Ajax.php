<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Migration;

use OrchardGrove\HeirloomSeo\ModuleInterface;

defined( 'ABSPATH' ) || exit;

/**
 * admin-ajax endpoint that drives the migration UI: `detect` lists sources with
 * importable data; `import` processes one batch so large sites never block.
 */
final class Ajax implements ModuleInterface {

	public const ACTION = 'heirloom_seo_migrate';

	private const BATCH = 100;

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';

		if ( 'detect' === $op ) {
			$sources = Importer::available();
			foreach ( $sources as $i => $source ) {
				// An unfinished run: the screen offers to resume it (0.7.34).
				$sources[ $i ]['resume'] = Importer::resumePoint( $source['key'] );
			}
			wp_send_json_success( [ 'sources' => $sources ] );
		}

		if ( 'import' === $op ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
			$key       = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
			$after     = isset( $_POST['after'] ) ? max( 0, (int) $_POST['after'] ) : 0;
			$overwrite = ! empty( $_POST['overwrite'] );
			// phpcs:enable

			$source = Importer::source( $key );
			if ( ! $source ) {
				wp_send_json_error( [ 'message' => 'unknown source' ], 400 );
			}
			$saved = $after > 0 ? Importer::resumePoint( $source->key() ) : null;
			if ( $saved && $saved['after'] === $after ) {
				// Continuing the run on record (each next batch, or Resume after a
				// rescan, which resets the checkbox): it keeps its mode.
				$overwrite = $saved['overwrite'];
			}

			$notes = [];
			if ( 0 === $after && $source instanceof Yoast ) {
				// Once per run, with the first batch. Site settings are carried
				// over from their own box (0.7.32), not as a side effect of this;
				// categories' and tags' own SEO fields come over with the posts.
				$terms = Yoast::importTerms( $overwrite, false );
				if ( $terms > 0 ) {
					/* translators: %d: number of categories and tags. */
					$notes[] = sprintf( _n( 'Imported Yoast’s SEO description or noindex for %d category or tag.', 'Imported Yoast’s SEO descriptions or noindex for %d categories and tags.', $terms, 'heirloom-seo' ), $terms );
				}
				$notes = array_merge( $notes, self::settingsHint() );
			}
			$result = ( new Importer() )->step( $source, $after, self::BATCH, $overwrite );
			wp_send_json_success(
				[
					'ids'      => $result['ids'],
					'imported' => $result['imported'],
					'failed'   => $result['failed'],
					'after'    => $result['cursor'],
					'done'     => $result['done'],
					'notes'    => $notes, // Shown under the progress bar.
				]
			);
		}

		wp_send_json_error( [ 'message' => 'bad op' ], 400 );
	}

	/**
	 * A line saying which Yoast site settings differ and where to carry them
	 * over; none when nothing is waiting.
	 *
	 * @return string[]
	 */
	public static function settingsHint(): array {
		$pending = array_intersect_key( Yoast::groupLabels(), Yoast::pending() );
		if ( ! $pending ) {
			return [];
		}
		return [
			sprintf(
				/* translators: %s: settings, e.g. "site verification codes, title formats and separator". */
				__( 'Some of Yoast’s site settings differ from Heirloom SEO’s (%s). This import doesn’t change settings: review them under “Carry over Yoast SEO settings”, below.', 'heirloom-seo' ),
				implode( ', ', $pending )
			),
		];
	}
}
