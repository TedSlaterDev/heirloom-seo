<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

use OrchardGrove\HeirloomSeo\ModuleInterface;

defined( 'ABSPATH' ) || exit;

/**
 * The AI tools screen's admin-ajax endpoint (0.7.46). One item per request, so
 * no request runs long and a run can be stopped after any of them.
 */
final class Ajax implements ModuleInterface {

	public const ACTION = 'heirloom_seo_ai_tools';

	/** Items one run may cover. */
	public const RUN_MAX = 500;

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Your account may not use the AI tools.', 'heirloom-seo' ) ], 403 );
		}
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'This page has been open too long. Reload it and carry on.', 'heirloom-seo' ) ], 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$op       = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$key      = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		$settings = new Settings();
		$tasks    = Task::all( $settings );

		if ( 'merge' === $op ) {
			$this->merge( $settings );
		}
		if ( 'dismiss' === $op ) {
			Merges::dismiss( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 );
			wp_send_json_success();
		}
		if ( 'undo' === $op ) {
			$this->undo( $tasks, isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '' );
		}

		$task = $tasks[ $key ] ?? null;
		if ( null === $task || ( 'links' === $key && ! $settings->linksOn() ) ) {
			wp_send_json_error( [ 'message' => __( 'That tool is turned off.', 'heirloom-seo' ) ], 400 );
		}

		switch ( $op ) {
			case 'start':
				$count = isset( $_POST['count'] ) ? max( 1, min( self::RUN_MAX, (int) $_POST['count'] ) ) : 10;
				$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
				wp_send_json_success( [ 'ids' => $task->pending( $count, $scope ) ] );
				break;

			case 'left': // After a run: what's left, and what it passed over.
				$left = $task->remaining( isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '' );
				wp_send_json_success(
					[
						'left'   => null === $left ? '' : number_format_i18n( $left ),
						'passed' => number_format_i18n( Drafts::passed( $key ) ),
					]
				);
				break;

			case 'run':
				$this->run( $settings, $task, isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 );
				break;

			case 'save':
				$items = isset( $_POST['items'] ) && is_array( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each task cleans its own value.
				$this->save( $task, $items );
				break;

			case 'skip':
				foreach ( isset( $_POST['ids'] ) ? array_map( 'intval', (array) $_POST['ids'] ) : [] as $id ) {
					Drafts::pass( $key, $id, 'skipped' );
				}
				wp_send_json_success( [ 'waiting' => Drafts::waiting( $key ) ] );
				break;

			case 'again':
				Drafts::forgetPassed( $key );
				wp_send_json_success();
				break;
		}
		// phpcs:enable
		wp_send_json_error( [ 'message' => 'unknown op' ], 400 );
	}

	private function run( Settings $settings, Task $task, int $id ): void {
		self::allowTime();
		$runner = new Runner( $settings );
		$result = $runner->run( $task, $id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}
		$html = 'draft' === $result['state'] ? Rows::draft( $task->key(), $id ) : '';
		wp_send_json_success(
			$result + [
				'html'  => $html,
				'title' => Rows::title( $task->key(), $id ),
				'cost'  => $runner->cost,
			]
		);
	}

	/** @param array<int|string,mixed> $items item ID => text, or for links the ticked ones. */
	private function save( Task $task, array $items ): void {
		$out = [];
		foreach ( array_slice( $items, 0, 100, true ) as $id => $value ) {
			$id   = (int) $id;
			$done = $task->save( $id, is_array( $value ) ? array_map( 'intval', $value ) : (string) $value );
			if ( true === $done ) {
				Drafts::drop( $task->key(), $id );
				/**
				 * Fires after an approved draft is saved, for caches and search
				 * indexes that should hear about it: an excerpt is saved without
				 * the post's usual update hooks.
				 *
				 * @param string $task 'excerpt', 'alt', 'category' or 'links'.
				 * @param int    $id   Post, attachment or category ID.
				 */
				do_action( 'heirloom_seo/assistant/saved', $task->key(), $id );
			} elseif ( is_wp_error( $done ) && in_array( $done->get_error_code(), [ 'taken', 'gone' ], true ) ) {
				Drafts::drop( $task->key(), $id ); // Nothing left to review.
			}
			$out[ $id ] = true === $done ? '' : $done->get_error_message();
		}
		if ( 'excerpt' === $task->key() && in_array( '', $out, true ) && ( new \OrchardGrove\HeirloomSeo\Settings\Options() )->bool( 'ai.llms_enabled' ) ) {
			\OrchardGrove\HeirloomSeo\Modules\Ai\LlmsTxt::markDirty(); // It lists excerpts.
		}
		wp_send_json_success( [ 'items' => (object) $out, 'waiting' => Drafts::waiting( $task->key() ) ] );
	}

	/** @param array<string,Task> $tasks */
	private function undo( array $tasks, string $key ): void {
		$entry = Drafts::entry( $key );
		if ( null === $entry || ! isset( $tasks[ $entry['task'] ] ) ) {
			wp_send_json_error( [ 'message' => __( 'It was undone already.', 'heirloom-seo' ) ] );
		}
		$done = $tasks[ $entry['task'] ]->undo( $entry );
		if ( is_wp_error( $done ) ) {
			wp_send_json_error( [ 'message' => $done->get_error_message() ] );
		}
		Drafts::dropEntry( $key );
		wp_send_json_success();
	}

	private function merge( Settings $settings ): void {
		self::allowTime();
		$done = ( new Merges( $settings ) )->run();
		if ( is_wp_error( $done ) ) {
			wp_send_json_error( [ 'message' => $done->get_error_message() ] );
		}
		wp_send_json_success( [ 'html' => Rows::merges() ] );
	}

	private static function allowTime(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- some hosts forbid it; one question can take a minute.
		}
	}
}
