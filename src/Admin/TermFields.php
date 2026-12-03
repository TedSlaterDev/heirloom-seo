<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Admin;

use OrchardGrove\HeirloomSeo\ModuleInterface;
use OrchardGrove\HeirloomSeo\Support\TermMeta;
use OrchardGrove\HeirloomSeo\Support\Text;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * An SEO description and a noindex box on the Edit Category / Edit Tag screen
 * (and any public taxonomy's), 0.7.34. Saved only from that form: Quick Edit
 * and REST updates fire the same `edited_term` hook without these fields, and
 * must leave them alone.
 */
final class TermFields implements ModuleInterface {

	public const NONCE = 'heirloom_seo_term_nonce';

	public function register(): void {
		add_action( 'admin_init', [ $this, 'hookTaxonomies' ] );
		add_action( 'edited_term', [ $this, 'save' ], 10, 3 );
	}

	public function hookTaxonomies(): void {
		foreach ( TermMeta::taxonomies() as $taxonomy ) {
			add_action( "{$taxonomy}_edit_form_fields", [ $this, 'render' ], 10, 1 );
		}
	}

	public function render( WP_Term $term ): void {
		$desc    = Text::editable( TermMeta::description( $term ) );
		$noindex = TermMeta::isNoindex( $term );
		wp_nonce_field( 'heirloom_seo_term_' . $term->term_id, self::NONCE );
		?>
		<tr class="form-field term-heirloom-seo-desc-wrap">
			<th scope="row"><label for="heirloom-seo-term-desc"><?php esc_html_e( 'SEO description', 'heirloom-seo' ); ?></label></th>
			<td>
				<textarea name="heirloom_seo_term[desc]" id="heirloom-seo-term-desc" rows="3" class="large-text"><?php echo esc_textarea( $desc ); ?></textarea>
				<p class="description"><?php esc_html_e( 'What search results and social cards show for this archive. Empty: the Description above. Variables such as %term_title% and %sitename% work.', 'heirloom-seo' ); ?></p>
			</td>
		</tr>
		<tr class="form-field term-heirloom-seo-noindex-wrap">
			<th scope="row"><?php esc_html_e( 'Search engines', 'heirloom-seo' ); ?></th>
			<td>
				<label><input type="checkbox" name="heirloom_seo_term[noindex]" value="1" <?php checked( $noindex ); ?> /> <?php esc_html_e( 'Hide this archive from search engines (noindex)', 'heirloom-seo' ); ?></label>
				<p class="description"><?php esc_html_e( 'It also leaves the sitemap. Posts in it stay as they are.', 'heirloom-seo' ); ?></p>
			</td>
		</tr>
		<?php
	}

	public function save( int $term_id, int $tt_id = 0, string $taxonomy = '' ): void {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is checked, the fields are sanitized below (and by the registered meta sanitizer).
		if ( ! isset( $_POST[ self::NONCE ], $_POST['heirloom_seo_term'] ) || ! is_array( $_POST['heirloom_seo_term'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), 'heirloom_seo_term_' . $term_id )
			|| ! current_user_can( 'edit_term', $term_id )
			|| ( '' !== $taxonomy && ! in_array( $taxonomy, TermMeta::taxonomies(), true ) ) ) {
			return;
		}
		$fields = wp_unslash( $_POST['heirloom_seo_term'] );
		// phpcs:enable

		// Text::template(), not sanitize_text_field(): that one drops anything shaped like %xx, as in "%category%".
		$desc = isset( $fields['desc'] ) && is_string( $fields['desc'] ) ? Text::template( $fields['desc'] ) : '';
		if ( '' === $desc ) {
			delete_term_meta( $term_id, TermMeta::DESC );
		} else {
			update_term_meta( $term_id, TermMeta::DESC, $desc );
		}
		TermMeta::setNoindex( $term_id, ! empty( $fields['noindex'] ) );
	}
}
