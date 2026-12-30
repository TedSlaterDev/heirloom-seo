<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

use OrchardGrove\HeirloomSeo\ModuleInterface;
use OrchardGrove\HeirloomSeo\Settings\Brand;
use OrchardGrove\HeirloomSeo\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Heirloom SEO → AI Tools (0.7.46): drafts of what a site is missing, for its
 * owner to review. Does nothing, and asks nobody anything, until they add an
 * API key of their own and press a button.
 */
final class Screen implements ModuleInterface {

	private const PAGE = 'heirloom-seo-ai-tools';
	private const SAVE = 'heirloom_seo_ai_setup';

	/** Drafts shown per page. */
	private const PER_PAGE = 25;

	private Settings $settings;

	public function __construct( private Options $options ) {}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'addMenu' ], 11 );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'admin_post_' . self::SAVE, [ $this, 'save' ] );
	}

	public function addMenu(): void {
		add_submenu_page(
			'heirloom-seo',
			__( 'AI Tools', 'heirloom-seo' ),
			__( 'AI Tools', 'heirloom-seo' ),
			'manage_options',
			self::PAGE,
			[ $this, 'render' ]
		);
	}

	public function assets( string $hook ): void {
		if ( false === strpos( $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'heirloom-seo-admin', HEIRLOOM_SEO_URL . 'assets/admin/admin.css', [], HEIRLOOM_SEO_VERSION );
		wp_enqueue_script( 'heirloom-seo-ai-tools', HEIRLOOM_SEO_URL . 'assets/admin/ai-tools.js', [ 'wp-a11y' ], HEIRLOOM_SEO_VERSION, true );
		wp_localize_script(
			'heirloom-seo-ai-tools',
			'hseoAiTools',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => Ajax::ACTION,
				'nonce'   => wp_create_nonce( Ajax::ACTION ),
				'i18n'    => [
					'starting'  => __( 'Finding what needs one…', 'heirloom-seo' ),
					'none'      => __( 'Nothing left to write here.', 'heirloom-seo' ),
					/* translators: 1: done, 2: total. */
					'progress'  => __( '%1$d of %2$d', 'heirloom-seo' ),
					/* translators: %d: number of drafts. */
					'drafts'    => __( 'Drafts written: %d.', 'heirloom-seo' ),
					/* translators: %d: number of items. */
					'nothing'   => __( 'Nothing to suggest for: %d.', 'heirloom-seo' ),
					/* translators: %d: number of items. */
					'failed'    => __( 'Didn’t work: %d.', 'heirloom-seo' ),
					/* translators: %s: an amount of money. */
					'cost'      => __( 'Cost: %s.', 'heirloom-seo' ),
					'cheap'     => __( 'less than $0.01', 'heirloom-seo' ),
					'finished'  => __( 'Finished.', 'heirloom-seo' ),
					'stopping'  => __( 'Stopping after the ones under way…', 'heirloom-seo' ),
					'stopped'   => __( 'Stopped.', 'heirloom-seo' ),
					'review'    => __( 'Review them below. Nothing is saved until you say so.', 'heirloom-seo' ),
					'trouble'   => __( 'Several in a row didn’t work, so the run stopped.', 'heirloom-seo' ),
					'server'    => __( 'Your server didn’t answer.', 'heirloom-seo' ),
					'saving'    => __( 'Saving…', 'heirloom-seo' ),
					'saved'     => __( 'Saved', 'heirloom-seo' ),
					'skipped'   => __( 'Skipped', 'heirloom-seo' ),
					'undone'    => __( 'Undone', 'heirloom-seo' ),
					'thinking'  => __( 'Reading your categories. This can take a minute.', 'heirloom-seo' ),
					/* translators: %d: number of drafts. */
					'saveAll'   => __( 'Save all %d', 'heirloom-seo' ),
					/* translators: 1: saved, 2: not saved. */
					'savedSome' => __( 'Saved: %1$d. Not saved: %2$d, see the notes below.', 'heirloom-seo' ),
					/* translators: %d: number of drafts. */
					'savedAll'  => __( 'Saved: %d.', 'heirloom-seo' ),
					/* translators: %d: number of drafts. */
					'skipAll'   => __( 'Skip all %d drafts on this page? They won’t be offered again unless you ask.', 'heirloom-seo' ),
					/* translators: %d: number of characters. */
					'chars'     => __( '%d characters', 'heirloom-seo' ),
					'waiting'   => __( 'to review', 'heirloom-seo' ),
					'leave'     => __( 'Drafts are still being written.', 'heirloom-seo' ),
				],
			]
		);
	}

	/** @return array<string,string> */
	private static function tabs(): array {
		return [
			'excerpt'  => __( 'Excerpts', 'heirloom-seo' ),
			'alt'      => __( 'Image alt text', 'heirloom-seo' ),
			'category' => __( 'Categories', 'heirloom-seo' ),
			'links'    => __( 'Internal links', 'heirloom-seo' ),
			'saved'    => __( 'Saved', 'heirloom-seo' ),
			'setup'    => __( 'Setup', 'heirloom-seo' ),
		];
	}

	/** @param array<string,int|string> $args */
	private static function url( string $tab, array $args = [] ): string {
		return add_query_arg( [ 'page' => self::PAGE, 'tab' => $tab ] + $args, admin_url( 'admin.php' ) );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$this->settings = new Settings();
		$ready          = [] !== $this->settings->providers();
		$tab            = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show.
		$tab            = isset( self::tabs()[ $tab ] ) ? $tab : ( $ready ? 'excerpt' : 'setup' );
		$icons          = [ 'excerpt' => 'editor-alignleft', 'alt' => 'format-image', 'category' => 'category', 'links' => 'admin-links', 'saved' => 'backup', 'setup' => 'admin-generic' ];
		?>
		<div class="wrap hseo-settings">
			<?php Brand::header( __( 'AI Tools', 'heirloom-seo' ), __( 'Drafts for what your site is missing. You review every one before it’s saved.', 'heirloom-seo' ) ); ?>
			<?php $this->notice(); ?>
			<nav class="hseo-tabs" aria-label="<?php esc_attr_e( 'AI tools', 'heirloom-seo' ); ?>">
				<?php
				foreach ( self::tabs() as $key => $label ) :
					$waiting = $ready && ! in_array( $key, [ 'saved', 'setup' ], true ) ? Drafts::waiting( $key ) : 0;
					?>
					<a href="<?php echo esc_url( self::url( $key ) ); ?>" class="hseo-tab<?php echo $key === $tab ? ' is-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><span class="dashicons dashicons-<?php echo esc_attr( $icons[ $key ] ); ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?>
						<?php if ( $waiting > 0 ) : ?>
							<span class="hseo-tab-count"><?php echo esc_html( number_format_i18n( $waiting ) ); ?><span class="screen-reader-text"> <?php esc_html_e( 'to review', 'heirloom-seo' ); ?></span></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<div class="hseo-layout"><div class="hseo-main">
				<?php
				if ( 'setup' === $tab ) {
					$this->setup();
				} elseif ( 'saved' === $tab ) {
					$this->saved();
				} elseif ( ! $ready ) {
					$this->notReady();
				} elseif ( 'links' === $tab && ! $this->settings->linksOn() ) {
					$this->linksOff();
				} else {
					$this->task( $tab );
				}
				?>
			</div></div>
		</div>
		<?php
	}

	// --- A job's tab -------------------------------------------------------------

	private function notReady(): void {
		echo '<div class="hseo-card"><h2 class="hseo-h2">' . esc_html__( 'Add a key to start', 'heirloom-seo' ) . '</h2><p>' . esc_html__( 'These tools use your own Claude or ChatGPT account, through an API key. You pay the provider directly, usually cents per hundred drafts.', 'heirloom-seo' ) . '</p><p><a class="button button-primary" href="' . esc_url( self::url( 'setup' ) ) . '">' . esc_html__( 'Go to Setup', 'heirloom-seo' ) . '</a></p></div>';
	}

	private function linksOff(): void {
		echo '<div class="hseo-card"><h2 class="hseo-h2">' . esc_html__( 'Internal links are off', 'heirloom-seo' ) . '</h2><p>' . esc_html__( 'Turned on, this tool looks at posts that link to none of your others, finds related ones, and suggests words already in the post to link. You choose which ones to add. It’s the only AI tool that changes the text of a post, so it has a switch of its own.', 'heirloom-seo' ) . '</p><p><a class="button button-primary" href="' . esc_url( self::url( 'setup' ) . '#hseo-ai-links' ) . '">' . esc_html__( 'Turn it on in Setup', 'heirloom-seo' ) . '</a></p></div>';
	}

	private function task( string $key ): void {
		$task  = Task::all( $this->settings )[ $key ];
		$text  = $this->words( $key );
		$scope = 'alt' === $key && isset( $_GET['scope'] ) && 'all' === $_GET['scope'] ? 'all' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which pictures to count.
		$left  = $task->remaining( $scope );
		$model = $this->settings->choice( $key );
		$price = $this->settings->price( $model['model'] );
		$each  = Models::estimate( $key, 1, $price );

		echo '<div class="hseo-card hseo-ai" data-task="' . esc_attr( $key ) . '" data-scope="' . esc_attr( $scope ) . '">';
		echo '<h2 class="hseo-h2">' . esc_html( $text['heading'] ) . '</h2><p>' . esc_html( $text['about'] ) . '</p>';

		if ( 'alt' === $key ) {
			$this->altScope( $scope );
		}
		if ( 0 === $left ) {
			echo '<p class="hseo-ai-left"><strong>' . esc_html( $text['none'] ) . '</strong></p>';
		} else {
			if ( null !== $left ) {
				echo '<p class="hseo-ai-left"><strong>' . sprintf( esc_html( $text['left'] ), '<span class="hseo-ai-left-now">' . esc_html( number_format_i18n( $left ) ) . '</span>' ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped piece by piece.
			}
			$this->runControls( $key, $left, $each, $model );
		}
		$this->passed( $key );
		echo '</div>';

		$this->review( $key );
		if ( 'category' === $key ) {
			$this->merges();
		}
	}

	/** @return array{heading:string,about:string,left:string,none:string} */
	private function words( string $key ): array {
		return match ( $key ) {
			'excerpt'  => [
				'heading' => __( 'Excerpts for posts without one', 'heirloom-seo' ),
				'about'   => __( 'One or two sentences drawn from the post, in its own voice. Search engines and social networks show them under your link, and many themes print them on archive pages. Newest posts first. Saving one leaves the post’s date alone.', 'heirloom-seo' ),
				/* translators: %s: number of posts. */
				'left'    => __( 'Published posts without an excerpt or a draft: %s', 'heirloom-seo' ),
				'none'    => __( 'Every published post has an excerpt, a draft, or was skipped.', 'heirloom-seo' ),
			],
			'alt'      => [
				'heading' => __( 'Alt text for pictures without any', 'heirloom-seo' ),
				'about'   => $this->options->bool( 'media.fill_alt' )
					? __( 'What the picture shows, for people who can’t see it and for search engines. It’s used for featured images, for pictures you add from now on, and for pictures already in posts that have none of their own.', 'heirloom-seo' )
					: __( 'What the picture shows, for people who can’t see it and for search engines. It’s used for featured images and for pictures you add from now on. To use it for pictures already in posts too, tick “Pictures in posts” under Settings → Advanced.', 'heirloom-seo' ),
				/* translators: %s: number of pictures. */
				'left'    => __( 'Pictures without alt text or a draft: %s', 'heirloom-seo' ),
				'none'    => __( 'Every one of these pictures has alt text, a draft, or was skipped.', 'heirloom-seo' ),
			],
			'category' => [
				'heading' => __( 'Descriptions for categories without one', 'heirloom-seo' ),
				'about'   => 'description' === $this->settings->categoryTarget()
					? __( 'Written from the category’s name and its latest headlines. Saved as the category’s own description, which many themes print at the top of its page. Biggest categories first.', 'heirloom-seo' )
					: __( 'Written from the category’s name and its latest headlines. Saved as its SEO description, which shows in search results and not on the page. Biggest categories first.', 'heirloom-seo' ),
				/* translators: %s: number of categories. */
				'left'    => __( 'Categories with posts but no description or draft: %s', 'heirloom-seo' ),
				'none'    => __( 'Every category with posts has a description, a draft, or was skipped.', 'heirloom-seo' ),
			],
			default    => [
				'heading' => __( 'Links between your posts', 'heirloom-seo' ),
				'about'   => __( 'Looks at recent posts that link to none of your others, finds related ones, and suggests words already in the post to link. Nothing else in the post changes, its date stays, and you can undo it.', 'heirloom-seo' ),
				'left'    => '%s',
				'none'    => '',
			],
		};
	}

	private function altScope( string $scope ): void {
		$choices = [
			''    => __( 'Featured images', 'heirloom-seo' ),
			'all' => __( 'Every picture in the Media Library', 'heirloom-seo' ),
		];
		echo '<p class="hseo-ai-scope">';
		foreach ( $choices as $value => $label ) {
			echo $value === $scope
				? '<strong aria-current="true">' . esc_html( $label ) . '</strong>'
				: '<a href="' . esc_url( self::url( 'alt', '' === $value ? [] : [ 'scope' => $value ] ) ) . '">' . esc_html( $label ) . '</a>';
			echo '' === $value ? ' <span aria-hidden="true">|</span> ' : '';
		}
		echo '</p>';
	}

	/** @param array{provider:string,model:string} $model */
	private function runControls( string $key, ?int $left, ?float $each, array $model ): void {
		$sizes = array_values( array_filter( [ 10, 25, 50, 100, 250, Ajax::RUN_MAX ], static fn( int $n ): bool => null === $left || $n < $left ) );
		if ( null !== $left && $left <= Ajax::RUN_MAX ) {
			$sizes[] = $left;
		}
		$pick = in_array( 25, $sizes, true ) ? 25 : $sizes[0];
		echo '<div class="hseo-ai-run"><label for="hseo-ai-count">' . esc_html__( 'How many', 'heirloom-seo' ) . '</label> <select id="hseo-ai-count" data-each="' . esc_attr( null === $each ? '' : (string) $each ) . '">';
		foreach ( $sizes as $n ) {
			echo '<option value="' . (int) $n . '"' . selected( $n, $pick, false ) . '>' . esc_html( number_format_i18n( $n ) ) . '</option>';
		}
		echo '</select> <button type="button" class="button button-primary hseo-ai-start">' . esc_html__( 'Write drafts', 'heirloom-seo' ) . '</button> <button type="button" class="button hseo-ai-stop" hidden>' . esc_html__( 'Stop', 'heirloom-seo' ) . '</button> ';
		echo '<span class="hseo-ai-estimate">';
		if ( null === $each ) {
			/* translators: %s: a model's name. */
			echo esc_html( sprintf( __( 'With %s, whose price Heirloom doesn’t know.', 'heirloom-seo' ), $model['model'] ) );
		} else {
			printf(
				/* translators: 1: an amount of money, 2: a model's name. */
				esc_html__( 'Estimate: %1$s, with %2$s.', 'heirloom-seo' ),
				'<strong class="hseo-ai-cost">' . esc_html( Spend::format( $each * $pick ) ) . '</strong>',
				esc_html( $model['model'] )
			);
		}
		echo ' <a href="' . esc_url( self::url( 'setup' ) . '#hseo-ai-models' ) . '">' . esc_html__( 'Change the model', 'heirloom-seo' ) . '</a></span></div>';
		echo '<div class="hseo-ai-progress" hidden><div class="hseo-migrate-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="' . esc_attr__( 'Drafts written', 'heirloom-seo' ) . '"><span></span></div><span class="hseo-ai-count-now" aria-hidden="true"></span></div>';
		echo '<p class="hseo-ai-status" role="status"></p><ul class="hseo-ai-trouble"></ul>';
	}

	private function passed( string $key ): void {
		$passed = Drafts::passed( $key );
		echo '<p class="description hseo-ai-passed"' . ( $passed > 0 ? '' : ' hidden' ) . '>' . sprintf( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped piece by piece.
			/* translators: %s: number of items. */
			esc_html__( 'Left out of new runs, because you skipped them or nothing came of them: %s.', 'heirloom-seo' ),
			'<span class="hseo-ai-passed-now">' . esc_html( number_format_i18n( $passed ) ) . '</span>'
		) . ' <button type="button" class="button-link hseo-ai-again">' . esc_html__( 'Offer them again', 'heirloom-seo' ) . '</button></p>';
	}

	private function review( string $key ): void {
		$waiting = Drafts::waiting( $key );
		$rows    = '';
		foreach ( Drafts::page( $key, self::PER_PAGE ) as $id ) {
			$row = Rows::draft( $key, $id );
			if ( '' === $row ) {
				Drafts::drop( $key, $id );
				--$waiting;
			}
			$rows .= $row;
		}
		echo '<div class="hseo-card hseo-ai-review" data-task="' . esc_attr( $key ) . '"' . ( '' === $rows ? ' hidden' : '' ) . '>';
		echo '<div class="hseo-ai-review-head"><h2 class="hseo-h2" tabindex="-1">' . esc_html__( 'To review', 'heirloom-seo' ) . ' <span class="hseo-ai-waiting" data-count="' . (int) max( 0, $waiting ) . '">' . esc_html( number_format_i18n( max( 0, $waiting ) ) ) . '</span></h2>';
		echo '<div><button type="button" class="button hseo-ai-save-all"></button> <button type="button" class="button-link hseo-ai-skip-all">' . esc_html__( 'Skip all', 'heirloom-seo' ) . '</button></div></div>';
		echo '<p class="hseo-ai-review-status" role="status"></p>';
		echo '<ul class="hseo-drafts">' . $rows . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Rows::draft().
		echo '<p class="hseo-ai-more"' . ( $waiting > self::PER_PAGE ? '' : ' hidden' ) . '><a class="button" href="' . esc_url( self::url( $key ) ) . '">' . esc_html__( 'Show the next ones', 'heirloom-seo' ) . '</a></p>';
		echo '</div>';
	}

	private function merges(): void {
		$count = Merges::count();
		$model = $this->settings->choice( 'merge' );
		$cost  = Models::estimate( 'merge', $count, $this->settings->price( $model['model'] ) );
		echo '<div class="hseo-card hseo-ai-merge"><h2 class="hseo-h2">' . esc_html__( 'Categories that could be merged', 'heirloom-seo' ) . '</h2>';
		echo '<p>' . esc_html__( 'Looks at the names and sizes of all your categories for doubles and leftovers. These are suggestions to read: Heirloom moves no posts and deletes no category. To merge two, open the smaller one’s posts, use Bulk edit to add the category you’re keeping, then delete the other. If its page had visitors or links, redirect its address.', 'heirloom-seo' ) . '</p>';
		if ( $count < 2 ) {
			echo '<p><strong>' . esc_html__( 'You have fewer than two categories.', 'heirloom-seo' ) . '</strong></p></div>';
			return;
		}
		echo '<div class="hseo-ai-run"><button type="button" class="button hseo-ai-merge-start">' . esc_html( null === Merges::last() ? __( 'Suggest merges', 'heirloom-seo' ) : __( 'Suggest again', 'heirloom-seo' ) ) . '</button> <span class="hseo-ai-estimate">' . esc_html(
			null === $cost
				/* translators: %s: a model's name. */
				? sprintf( __( 'With %s, whose price Heirloom doesn’t know.', 'heirloom-seo' ), $model['model'] )
				/* translators: 1: an amount of money, 2: a model's name, 3: number of categories. */
				: sprintf( __( 'Estimate: %1$s, with %2$s, for %3$s categories.', 'heirloom-seo' ), Spend::format( $cost ), $model['model'], number_format_i18n( $count ) )
		) . '</span><span class="spinner"></span></div><p class="hseo-ai-merge-status" role="status"></p>';
		echo '<div class="hseo-ai-merge-list">' . Rows::merges() . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Rows::merges().
	}

	// --- Saved -------------------------------------------------------------------

	private function saved(): void {
		$entries = Drafts::entries();
		echo '<div class="hseo-card hseo-ai-saved"><h2 class="hseo-h2">' . esc_html__( 'What you saved', 'heirloom-seo' ) . '</h2>';
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'Nothing yet. Drafts you save are listed here, with an Undo for each.', 'heirloom-seo' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'The last 500 are kept. Undo takes back only what Heirloom saved; anything you’ve changed since stays.', 'heirloom-seo' ) . '</p>';
		$page  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page to show.
		$pages = (int) ceil( count( $entries ) / 50 );
		$names = [ 'excerpt' => __( 'Excerpt', 'heirloom-seo' ), 'alt' => __( 'Alt text', 'heirloom-seo' ), 'category' => __( 'Category description', 'heirloom-seo' ), 'links' => __( 'Links', 'heirloom-seo' ) ];
		echo '<ul class="hseo-drafts">';
		foreach ( array_slice( $entries, ( min( $page, max( 1, $pages ) ) - 1 ) * 50, 50 ) as $entry ) {
			$title = Rows::title( (string) $entry['task'], (int) $entry['id'] );
			echo '<li class="hseo-draft" data-key="' . esc_attr( (string) $entry['key'] ) . '"><div class="hseo-draft-head"><div><strong><a href="' . esc_url( Rows::editUrl( (string) $entry['task'], (int) $entry['id'] ) ) . '">' . esc_html( $title ) . '</a></strong><span class="hseo-draft-meta">' . esc_html(
				/* translators: 1: what was saved, such as "Excerpt", 2: a length of time, such as "5 minutes". */
				sprintf( __( '%1$s, %2$s ago', 'heirloom-seo' ), $names[ $entry['task'] ] ?? '', human_time_diff( (int) $entry['time'] ) )
			) . '</span></div></div><div class="hseo-draft-body">' . esc_html( html_entity_decode( (string) $entry['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . '</div><div class="hseo-draft-actions"><button type="button" class="button hseo-ai-undo" aria-label="' . esc_attr(
				/* translators: %s: the title of a post, picture or category. */
				sprintf( __( 'Undo for %s', 'heirloom-seo' ), $title )
			) . '">' . esc_html__( 'Undo', 'heirloom-seo' ) . '</button><span class="hseo-draft-note" role="status"></span></div></li>';
		}
		echo '</ul>';
		if ( $pages > 1 ) {
			echo '<p class="hseo-ai-pages">' . wp_kses_post( (string) paginate_links( [ 'base' => add_query_arg( 'paged', '%#%', self::url( 'saved' ) ), 'format' => '', 'current' => $page, 'total' => $pages ] ) ) . '</p>';
		}
		echo '</div>';
	}

	// --- Setup -------------------------------------------------------------------

	private function setup(): void {
		$s = $this->settings;
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hseo-ai-setup" autocomplete="off">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '" />';
		wp_nonce_field( self::SAVE );

		echo '<div class="hseo-card"><h2 class="hseo-h2">' . esc_html__( 'Your API keys', 'heirloom-seo' ) . '</h2>';
		echo '<p>' . esc_html__( 'Add either one, or both and pick per job. The tools send what a job needs to that provider when you press a button, and never otherwise: a post’s text, a picture, or category names and headlines. Posts that are hidden from search engines, password-protected or left out of AI exports are never sent.', 'heirloom-seo' ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		foreach ( Settings::allProviders() as $provider ) {
			$this->keyRow( $provider );
		}
		echo '</table>';
		$spent = Spend::thisMonth();
		if ( $spent > 0 ) {
			/* translators: %s: an amount of money. */
			echo '<p>' . esc_html( sprintf( __( 'Spent this month, by Heirloom’s own count: %s. Your provider’s bill is the exact one.', 'heirloom-seo' ), Spend::format( $spent ) ) ) . '</p>';
		}
		echo '</div>';

		if ( $s->providers() ) {
			$this->modelRows();
		}

		echo '<div class="hseo-card"><h2 class="hseo-h2">' . esc_html__( 'How drafts are written', 'heirloom-seo' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="hseo-ai-notes">' . esc_html__( 'Notes for the writer', 'heirloom-seo' ) . '</label></th><td><textarea id="hseo-ai-notes" name="hseo_ai[notes]" rows="4" class="large-text" maxlength="2000" aria-describedby="hseo-ai-notes-help">' . esc_textarea( $s->notes() ) . '</textarea><p class="description" id="hseo-ai-notes-help">' . esc_html__( 'Optional. Your voice, words you do or don’t use, what to call things. Drafts already follow each post’s own voice and add no facts to it.', 'heirloom-seo' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Category descriptions', 'heirloom-seo' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Where category descriptions are saved', 'heirloom-seo' ) . '</legend>';
		foreach ( [
			'seo'         => __( 'As the category’s SEO description: shown in search results, not on the page', 'heirloom-seo' ),
			'description' => __( 'As the category’s own description: many themes also print it at the top of the category’s page', 'heirloom-seo' ),
		] as $value => $label ) {
			echo '<label><input type="radio" name="hseo_ai[category_target]" value="' . esc_attr( $value ) . '"' . checked( $s->categoryTarget(), $value, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
		}
		echo '</fieldset></td></tr>';
		echo '<tr id="hseo-ai-links"><th scope="row">' . esc_html__( 'Internal links', 'heirloom-seo' ) . '</th><td><label><input type="checkbox" name="hseo_ai[links]" value="1"' . checked( $s->linksOn(), true, false ) . ' /> ' . esc_html__( 'Suggest links between my posts', 'heirloom-seo' ) . '</label><p class="description">' . esc_html__( 'Adds only the links you tick, on words already in the post.', 'heirloom-seo' ) . '</p></td></tr>';
		echo '</table></div>';

		submit_button( __( 'Save setup', 'heirloom-seo' ) );
		echo '</form>';
	}

	private function keyRow( string $provider ): void {
		$key  = $this->settings->key( $provider );
		$id   = 'hseo-ai-key-' . $provider;
		$make = 'openai' === $provider ? 'https://platform.openai.com/api-keys' : 'https://console.anthropic.com/settings/keys';
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( Settings::providerName( $provider ) ) . '</label></th><td>';
		if ( Settings::keyIsConstant( $provider ) ) {
			/* translators: %s: the name of a PHP constant. */
			echo '<input type="password" id="' . esc_attr( $id ) . '" class="regular-text" value="" disabled /><p class="description">' . esc_html( sprintf( __( 'Set in wp-config.php as %s.', 'heirloom-seo' ), Settings::constantName( $provider ) ) ) . '</p>';
		} else {
			$holder = '' === $key ? '' : sprintf(
				/* translators: %s: the last four characters of the key. */
				__( 'Saved, ends in %s', 'heirloom-seo' ),
				substr( $key, -4 )
			);
			echo '<input type="password" id="' . esc_attr( $id ) . '" name="hseo_ai[keys][' . esc_attr( $provider ) . ']" class="regular-text" value="" placeholder="' . esc_attr( $holder ) . '" autocomplete="new-password" spellcheck="false" aria-describedby="' . esc_attr( $id ) . '-help" />';
			echo '<p class="description" id="' . esc_attr( $id ) . '-help">';
			if ( '' !== $key ) {
				echo esc_html__( 'Leave this empty to keep the saved key.', 'heirloom-seo' ) . ' <label><input type="checkbox" name="hseo_ai[remove][' . esc_attr( $provider ) . ']" value="1" /> ' . esc_html__( 'Remove it', 'heirloom-seo' ) . '</label>';
			} else {
				echo '<a href="' . esc_url( $make ) . '" target="_blank" rel="noopener">' . esc_html__( 'Create a key', 'heirloom-seo' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'heirloom-seo' ) . '</span></a> ' . esc_html__( 'on the provider’s site. API use is billed apart from a Claude or ChatGPT subscription.', 'heirloom-seo' );
			}
			echo '</p>';
		}
		if ( '' !== $key ) {
			$at = Models::refreshedAt( $provider );
			echo '<p><button type="submit" class="button" name="refresh" value="' . esc_attr( $provider ) . '">' . esc_html__( 'Refresh models', 'heirloom-seo' ) . '</button> <span class="description">' . esc_html(
				$at > 0
					/* translators: %s: a length of time, such as "2 days". */
					? sprintf( __( 'List checked %s ago. Also saves this page.', 'heirloom-seo' ), human_time_diff( $at ) )
					: __( 'Asks the provider which models your key can use. Also saves this page.', 'heirloom-seo' )
			) . '</span></p>';
		}
		echo '</td></tr>';
	}

	/** @return array<string,string> job => what 1,000 of them are called, for the price line. */
	private static function jobs(): array {
		return [
			'excerpt'  => __( 'Excerpts', 'heirloom-seo' ),
			'alt'      => __( 'Image alt text', 'heirloom-seo' ),
			'category' => __( 'Category descriptions', 'heirloom-seo' ),
			'merge'    => __( 'Category merges', 'heirloom-seo' ),
			'links'    => __( 'Internal links', 'heirloom-seo' ),
		];
	}

	private function modelRows(): void {
		$s = $this->settings;
		echo '<div class="hseo-card" id="hseo-ai-models"><h2 class="hseo-h2">' . esc_html__( 'A model for each job', 'heirloom-seo' ) . '</h2><table class="form-table" role="presentation">';
		foreach ( self::jobs() as $task => $label ) {
			$id    = 'hseo-ai-model-' . $task;
			$first = $s->providers()[0];
			$auto  = Models::recommended( $task, $first );
			$saved = $s->savedChoice( $task );
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
			echo '<select id="' . esc_attr( $id ) . '" class="hseo-ai-model" name="hseo_ai[models][' . esc_attr( $task ) . ']" aria-describedby="' . esc_attr( $id ) . '-price">';
			/* translators: %s: a model's name. */
			echo '<option value="" data-line="' . esc_attr( $this->priceLine( $task, $auto ) ) . '">' . esc_html( sprintf( __( 'Recommended: %s', 'heirloom-seo' ), $auto ) ) . '</option>';
			foreach ( $s->providers() as $provider ) {
				$models = Models::available( $provider );
				if ( str_starts_with( $saved, $provider . ':' ) && ! in_array( substr( $saved, strlen( $provider ) + 1 ), $models, true ) ) {
					$models[] = substr( $saved, strlen( $provider ) + 1 ); // No longer listed, but still chosen.
				}
				echo '<optgroup label="' . esc_attr( Settings::providerName( $provider ) ) . '">';
				foreach ( $models as $model ) {
					$value = $provider . ':' . $model;
					$best  = Models::recommended( $task, $provider ) === $model;
					echo '<option value="' . esc_attr( $value ) . '"' . selected( $saved, $value, false ) . ' data-line="' . esc_attr( $this->priceLine( $task, $model ) ) . '">' . esc_html( $best ? $model . ' (' . __( 'recommended', 'heirloom-seo' ) . ')' : $model ) . '</option>';
				}
				echo '</optgroup>';
			}
			$now = $s->choice( $task )['model'];
			echo '</select><p class="description" id="' . esc_attr( $id ) . '-price"><span class="hseo-ai-price" aria-live="polite">' . esc_html( $this->priceLine( $task, $now ) ) . '</span><br />' . esc_html( Models::reason( $task ) ) . '</p></td></tr>';
		}
		echo '</table>';

		echo '<details class="hseo-ai-prices"' . ( $this->anyPriceUnknown() ? ' open' : '' ) . '><summary>' . esc_html__( 'All models and their prices', 'heirloom-seo' ) . '</summary><p class="description">' . esc_html(
			sprintf(
				/* translators: %s: a date. */
				__( 'US dollars per million tokens, as the providers listed them on %s. The providers’ model lists carry no prices, so a brand-new model shows none until you fill it in or Heirloom is updated. Type your own over any of them; empty a pair to go back.', 'heirloom-seo' ),
				date_i18n( (string) get_option( 'date_format' ), (int) strtotime( Models::PRICES_CHECKED . ' 12:00 UTC' ) )
			)
		) . ' <a href="https://platform.claude.com/docs/en/about-claude/pricing" target="_blank" rel="noopener">' . esc_html__( 'Claude prices', 'heirloom-seo' ) . '</a>, <a href="https://developers.openai.com/api/docs/pricing" target="_blank" rel="noopener">' . esc_html__( 'OpenAI prices', 'heirloom-seo' ) . '</a>.</p>';
		echo '<table class="hseo-ai-price-table"><thead><tr><th scope="col">' . esc_html__( 'Model', 'heirloom-seo' ) . '</th><th scope="col">' . esc_html__( 'In', 'heirloom-seo' ) . '</th><th scope="col">' . esc_html__( 'Out', 'heirloom-seo' ) . '</th><th scope="col">' . esc_html__( 'Recommended for', 'heirloom-seo' ) . '</th></tr></thead><tbody>';
		foreach ( $s->providers() as $provider ) {
			foreach ( Models::available( $provider ) as $model ) {
				$known = Models::price( $model );
				$own   = $s->ownPrice( $model );
				$for   = array_filter( self::jobs(), static fn( string $task ): bool => Models::recommended( $task, $provider ) === $model, ARRAY_FILTER_USE_KEY );
				echo '<tr><th scope="row">' . esc_html( $model ) . '</th>';
				foreach ( [ 'in' => __( 'Price in for %s', 'heirloom-seo' ), 'out' => __( 'Price out for %s', 'heirloom-seo' ) ] as $side => $label ) {
					$i = 'in' === $side ? 0 : 1;
					echo '<td><input type="text" inputmode="decimal" size="6" name="hseo_ai[prices][' . esc_attr( $model ) . '][' . esc_attr( $side ) . ']" value="' . esc_attr( $own ? self::number( $own[ $i ] ) : '' ) . '" placeholder="' . esc_attr( $known ? self::number( $known[ $i ] ) : '?' ) . '" aria-label="' . esc_attr( sprintf( $label, $model ) ) . '" /></td>';
				}
				echo '<td>' . esc_html( implode( ', ', $for ) ) . '</td></tr>';
			}
		}
		echo '</tbody></table></details></div>';
	}

	private function anyPriceUnknown(): bool {
		foreach ( Models::TASKS as $task ) {
			if ( null === $this->settings->price( $this->settings->choice( $task )['model'] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function number( float $price ): string {
		return rtrim( rtrim( number_format( $price, 4, '.', '' ), '0' ), '.' );
	}

	private function priceLine( string $task, string $model ): string {
		$price = $this->settings->price( $model );
		if ( null === $price ) {
			return __( 'Price not known. Fill it in below to see estimates.', 'heirloom-seo' );
		}
		$rate = sprintf(
			/* translators: 1: price in, 2: price out, both in dollars. */
			__( '$%1$s in, $%2$s out per million tokens.', 'heirloom-seo' ),
			number_format_i18n( $price[0], $price[0] < 1 ? 2 : ( floor( $price[0] ) === $price[0] ? 0 : 2 ) ),
			number_format_i18n( $price[1], $price[1] < 1 ? 2 : ( floor( $price[1] ) === $price[1] ? 0 : 2 ) )
		);
		if ( 'merge' === $task ) {
			/* translators: %s: an amount of money. */
			return $rate . ' ' . sprintf( __( 'Estimate for all your categories: %s.', 'heirloom-seo' ), Spend::format( (float) Models::estimate( $task, Merges::count(), $price ) ) );
		}
		/* translators: %s: an amount of money. */
		return $rate . ' ' . sprintf( __( 'Estimate for 1,000: %s.', 'heirloom-seo' ), Spend::format( (float) Models::estimate( $task, 1000, $price ) ) );
	}

	/** admin-post.php: the Setup form, and its two Refresh buttons. */
	public function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Your account may not change this.', 'heirloom-seo' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::SAVE );

		$input    = isset( $_POST['hseo_ai'] ) && is_array( $_POST['hseo_ai'] ) ? wp_unslash( $_POST['hseo_ai'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings::save() checks each field.
		$refresh  = isset( $_POST['refresh'] ) ? sanitize_key( wp_unslash( $_POST['refresh'] ) ) : '';
		$settings = new Settings();
		$before   = array_combine( Settings::allProviders(), array_map( [ $settings, 'key' ], Settings::allProviders() ) );
		$settings->save( $input );

		$notes = [ [ 'success', __( 'Setup saved.', 'heirloom-seo' ) ] ];
		foreach ( Settings::allProviders() as $provider ) {
			$key   = $settings->key( $provider );
			$typed = '' !== trim( (string) ( $input['keys'][ $provider ] ?? '' ) ) && empty( $input['remove'][ $provider ] );
			$name  = Settings::providerName( $provider );
			if ( $typed && $key === $before[ $provider ] && ! Settings::keyIsConstant( $provider ) && trim( (string) $input['keys'][ $provider ] ) !== $key ) {
				/* translators: %s: Claude (Anthropic) or ChatGPT (OpenAI). */
				$notes[] = [ 'error', sprintf( __( 'What you typed for %s doesn’t look like an API key, so it wasn’t saved.', 'heirloom-seo' ), $name ) ];
				continue;
			}
			if ( '' === $key || ( $key === $before[ $provider ] && $refresh !== $provider ) ) {
				continue;
			}
			// A new key is tried at once, by asking for its list of models. That costs nothing.
			$new = Models::refresh( $provider, $key );
			if ( is_wp_error( $new ) ) {
				$notes[] = [ 'error', $name . ': ' . $new->get_error_message() ];
			} else {
				$count   = count( Models::available( $provider ) );
				$notes[] = [
					'success',
					/* translators: 1: Claude (Anthropic) or ChatGPT (OpenAI), 2: number of models. */
					sprintf( __( '%1$s works. Models to choose from: %2$d.', 'heirloom-seo' ), $name, $count )
						/* translators: %s: names of models. */
						. ( $new ? ' ' . sprintf( __( 'New in the list: %s.', 'heirloom-seo' ), implode( ', ', $new ) ) : '' ),
				];
			}
		}
		set_transient( 'hseo_ai_notice_' . get_current_user_id(), $notes, 60 );
		wp_safe_redirect( self::url( 'setup' ) );
		exit;
	}

	private function notice(): void {
		$notes = get_transient( 'hseo_ai_notice_' . get_current_user_id() );
		if ( ! is_array( $notes ) ) {
			return;
		}
		delete_transient( 'hseo_ai_notice_' . get_current_user_id() );
		foreach ( $notes as $note ) {
			echo '<div class="notice notice-' . esc_attr( (string) $note[0] ) . ' is-dismissible"><p>' . esc_html( (string) $note[1] ) . '</p></div>';
		}
	}
}
