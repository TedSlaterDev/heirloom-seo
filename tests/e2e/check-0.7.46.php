<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.46 (AI tools): the real screen and its endpoint over HTTP, with
// tests/e2e/fake-ai.php standing in for both providers. Real WordPress + MySQL 8.4,
// ONLY the throwaway site from tests/e2e/setup.sh: it adds posts, pictures and
// categories, and leaves them there to look at.
//
//   cp tests/e2e/fake-ai.php <scratch>/wp/wp-content/mu-plugins/
//   (serve: PHP_CLI_SERVER_WORKERS=4 php -S localhost:<port> -t <scratch>/wp tests/e2e/router.php)
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.46.php
// Ends with "E2E ALL PASS" or "E2E FAILED".
use OrchardGrove\HeirloomSeo\Settings\Options;

$fails = 0;
$check = static function ( string $name, bool $ok, mixed $detail = '' ) use ( &$fails ): void {
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : '  -- ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) ) . "\n";
};
if ( ! has_filter( 'pre_http_request' ) ) {
	exit( "Copy tests/e2e/fake-ai.php to mu-plugins first.\n" );
}
global $wpdb;
wp_set_current_user( 1 );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'heirloom\\_seo\\_ai%' OR option_name LIKE 'fake\\_ai%'" );
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_heirloom\\_seo\\_ai\\_%'" );
$wpdb->query( "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE '\\_heirloom\\_seo\\_%'" );
wp_cache_flush();
$o = get_option( Options::OPTION, [] );
update_option( Options::OPTION, array_replace_recursive( is_array( $o ) ? $o : [], [ 'media' => [ 'fill_alt' => false ] ] ) );
foreach ( get_posts( [ 'post_type' => [ 'post', 'attachment' ], 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] ) as $id ) {
	wp_delete_post( $id, true );
}
foreach ( get_terms( [ 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids' ] ) as $id ) {
	wp_delete_term( $id, 'category' );
}
$log = WP_CONTENT_DIR . '/fake-ai.jsonl';
@unlink( $log );
$sent = static fn(): array => is_file( $log ) ? array_map( static fn( $l ) => json_decode( $l, true ), file( $log ) ) : [];

// --- A small site -------------------------------------------------------------------
require_once ABSPATH . 'wp-admin/includes/image.php';
$cats = [];
foreach ( [ 'Storms', 'Storm', 'City &amp; Council', 'Empty one' ] as $name ) {
	$cats[ $name ] = wp_insert_term( $name, 'category' )['term_id'];
}
$picture = static function ( int $w, int $h, string $name, int $post ): int {
	$im = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, $w, $h, imagecolorallocate( $im, 90, 140, 160 ) );
	imagefilledellipse( $im, (int) ( $w / 2 ), (int) ( $h / 2 ), (int) ( $h / 2 ), (int) ( $h / 2 ), imagecolorallocate( $im, 200, 60, 40 ) );
	ob_start();
	imagejpeg( $im, null, 85 );
	$file = wp_upload_bits( $name, null, ob_get_clean() );
	$id   = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => $name, 'post_status' => 'inherit' ], $file['file'], $post );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file['file'] ) );
	return $id;
};
$body  = "<!-- wp:paragraph -->\n<p>%s The storm damage near the river was worse than anyone said, and the council&#8217;s budget can’t cover it. Residents of “Old Town” asked why the bridge repairs stopped in May, and nobody on the dais had an answer for them that night. The next meeting is in two weeks, and the mayor promised a list of streets with dates next to them by then.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:html -->\n<script>var embed = 1;</script>\n<!-- /wp:html -->";
$posts = [];
foreach ( [ 'Storm tears through Old Town', 'Bridge repairs stall again', 'Council’s budget fight &amp; the river', 'A storm, a bridge and an angry council' ] as $i => $title ) {
	$when        = gmdate( 'Y-m-d H:i:s', time() - ( 40 - $i ) * DAY_IN_SECONDS );
	$posts[ $i ] = wp_insert_post( wp_slash( [ 'post_title' => $title, 'post_content' => sprintf( $body, "The town woke to story number {$i}." ), 'post_status' => 'publish', 'post_date' => $when, 'post_date_gmt' => $when, 'post_category' => [ $cats['Storms'], $i < 1 ? $cats['Storm'] : $cats['City &amp; Council'] ], 'tags_input' => [ 'old town' ] ] ) );
	$wpdb->update( $wpdb->posts, [ 'post_modified' => $when, 'post_modified_gmt' => $when ], [ 'ID' => $posts[ $i ] ] );
	clean_post_cache( $posts[ $i ] );
	set_post_thumbnail( $posts[ $i ], $picture( 0 === $i ? 2000 : 640, 0 === $i ? 1200 : 400, "old-town-flood-{$i}.jpg", $posts[ $i ] ) );
}
$secret = wp_insert_post( [ 'post_title' => 'For members', 'post_content' => sprintf( $body, 'MEMBERS ONLY WORDS.' ), 'post_status' => 'publish', 'post_password' => 'x' ] );
$hidden = wp_insert_post( [ 'post_title' => 'Kept out of search', 'post_content' => sprintf( $body, 'HIDDEN WORDS.' ), 'post_status' => 'publish', 'post_category' => [ $cats['Storms'] ] ] );
update_post_meta( $hidden, '_heirloom_seo_noindex', '1' );
$html_before = get_post( $posts[3] )->post_content;

// --- As a browser would --------------------------------------------------------------
$until  = time() + DAY_IN_SECONDS;
$token  = WP_Session_Tokens::get_instance( 1 )->create( $until );
$cookie = AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( 1, $until, 'auth', $token ) ) . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( 1, $until, 'logged_in', $token ) );
$http   = static function ( string $path, ?array $post = null ) use ( $cookie ): string {
	$opt = [ 'timeout' => 60, 'ignore_errors' => true, 'header' => "Cookie: {$cookie}\r\nContent-Type: application/x-www-form-urlencoded" ];
	return (string) file_get_contents( admin_url( $path ), false, stream_context_create( [ 'http' => null === $post ? $opt : $opt + [ 'method' => 'POST', 'content' => http_build_query( $post ) ] ] ) );
};
$screen = static fn( string $tab, string $more = '' ): string => $http( "admin.php?page=heirloom-seo-ai-tools&tab={$tab}{$more}" );
$setup  = static function ( array $fields, array $more = [] ) use ( $http, $screen ): string {
	preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', $screen( 'setup' ), $m );
	return $http( 'admin-post.php', [ 'action' => 'heirloom_seo_ai_setup', '_wpnonce' => $m[1] ?? '', 'hseo_ai' => $fields ] + $more );
};
$ajax   = static function ( array $data ) use ( $http, $screen ): array {
	static $nonce = null;
	if ( null === $nonce ) {
		preg_match( '/hseoAiTools = .*?"nonce":"([a-f0-9]+)"/', $screen( 'setup' ), $m );
		$nonce = $m[1] ?? '';
	}
	return (array) json_decode( $http( 'admin-ajax.php', $data + [ 'action' => 'heirloom_seo_ai_tools', 'nonce' => $nonce ] ), true );
};
$fresh  = static function ( int $id ): WP_Post {
	wp_cache_flush();
	return get_post( $id );
};

// --- Setup -----------------------------------------------------------------------------
$check( 'no key: Setup opens, jobs point to it', str_contains( $screen( '' ), 'Your API keys' ) && str_contains( $screen( 'excerpt' ), 'Add a key to start' ) );
$page = $setup( [ 'keys' => [ 'anthropic' => 'sk-wrong-key-123' ] ] );
$check( 'a wrong key is told at once', str_contains( $page, 'refused the API key' ) && ! str_contains( $page, 'sk-wrong' ) );
$page = $setup( [ 'keys' => [ 'anthropic' => 'sk-test-claude-1234', 'openai' => 'sk-test-openai-9876' ], 'notes' => 'Say "Old Town", never "downtown".' ] );
$check( 'good keys: both work, and are not in the page', str_contains( $page, 'Claude (Anthropic) works' ) && str_contains( $page, 'ChatGPT (OpenAI) works' ) && str_contains( $page, 'ends in 9876' ) && ! str_contains( $page, 'sk-test' ) );
$check( 'the refreshed lists are offered, with a price or a "?"', str_contains( $page, 'value="anthropic:claude-haiku-6"' ) && str_contains( $page, 'Price not known' ) && ! str_contains( $page, 'gpt-audio' ) );
$check( 'the recommended models are named', 3 === substr_count( $page, 'Recommended: claude-haiku-5-5' ) && 2 === substr_count( $page, 'Recommended: claude-sonnet-5-6' ) );
$check( 'the AI option is not autoloaded', 'off' === $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'heirloom_seo_ai'" ) );
$check( 'the endpoint refuses a wrong nonce', false === ( json_decode( $http( 'admin-ajax.php', [ 'action' => 'heirloom_seo_ai_tools', 'nonce' => 'x', 'op' => 'start', 'task' => 'excerpt' ] ), true )['success'] ?? null ) );

// --- Excerpts --------------------------------------------------------------------------
$page = $screen( 'excerpt' );
$check( 'counts posts without an excerpt', str_contains( strip_tags( $page ), 'Published posts without an excerpt or a draft: 5' ), strip_tags( strstr( $page, 'hseo-ai-left' ) ?: '' ) );
$ids = $ajax( [ 'op' => 'start', 'task' => 'excerpt', 'count' => 100 ] )['data']['ids'] ?? [];
$check( 'the run covers them, newest first, without the passworded one', [ $hidden, $posts[3], $posts[2], $posts[1], $posts[0] ] === $ids, $ids );
$states = [];
foreach ( $ids as $id ) {
	$states[ $id ] = $ajax( [ 'op' => 'run', 'task' => 'excerpt', 'id' => $id ] )['data'] ?? [];
}
$check( 'the noindex post is not sent', 'nothing' === $states[ $hidden ]['state'] );
$check( 'the others are drafted, with a row and a cost', 'draft' === $states[ $posts[3] ]['state'] && str_contains( $states[ $posts[3] ]['html'], '<textarea' ) && 290 === $states[ $posts[3] ]['cost'], $states[ $posts[3] ] );
$all = wp_json_encode( $sent() );
$check( 'nothing hidden was sent', ! str_contains( $all, 'HIDDEN WORDS' ) && ! str_contains( $all, 'MEMBERS ONLY' ) );
$check( 'nor scripts, block markup or the site address', ! str_contains( $all, 'var embed' ) && ! str_contains( $all, 'wp:paragraph' ) && ! str_contains( $all, 'localhost' ) );
$check( 'the owner’s notes are', str_contains( $sent()[0]['system'], 'never "downtown"' ) );
$check( 'nothing is saved yet', '' === $fresh( $posts[3] )->post_excerpt );
$page = $screen( 'excerpt' );
$check( 'the drafts wait on the page after a reload', 4 === substr_count( $page, 'class="hseo-draft"' ) && str_contains( $page, 'data-count="4"' ) );
$before = $fresh( $posts[3] )->post_modified;
$got    = $ajax( [ 'op' => 'save', 'task' => 'excerpt', 'items' => [ $posts[3] => "It's the \"storm\" & the <b>bridge</b> \\ again.", $posts[2] => '   ' ] ] )['data'];
$check( 'the edited one is saved, as typed', "It's the \"storm\" & the bridge \\ again." === $fresh( $posts[3] )->post_excerpt, $fresh( $posts[3] )->post_excerpt );
$check( 'an empty one is not', '' === $fresh( $posts[2] )->post_excerpt && '' !== $got['items'][ $posts[2] ] && 3 === $got['waiting'], $got );
$check( 'the modified date stays', $before === $fresh( $posts[3] )->post_modified );
$front = $http( '../?p=' . $posts[3] );
$check( 'the page’s description uses it', (bool) preg_match( '~<meta name="description" content="[^"]*bridge \\\\ again~', $front ) );
$ajax( [ 'op' => 'skip', 'task' => 'excerpt', 'ids' => [ $posts[2] ] ] );
$check( 'a skipped one is not offered again', [] === ( $ajax( [ 'op' => 'start', 'task' => 'excerpt', 'count' => 10 ] )['data']['ids'] ?? null ) );
$ajax( [ 'op' => 'again', 'task' => 'excerpt' ] );
$check( 'until asked for', in_array( $posts[2], $ajax( [ 'op' => 'start', 'task' => 'excerpt', 'count' => 10 ] )['data']['ids'], true ) );

// --- Alt text ----------------------------------------------------------------------------
$ids = $ajax( [ 'op' => 'start', 'task' => 'alt', 'count' => 100 ] )['data']['ids'];
$check( 'four featured pictures lack alt text', 4 === count( $ids ), $ids );
foreach ( $ids as $id ) {
	$last = $ajax( [ 'op' => 'run', 'task' => 'alt', 'id' => $id ] )['data'] ?? [];
	$check( "picture {$id} is drafted", 'draft' === ( $last['state'] ?? '' ), $last );
}
$sizes = array_column( array_filter( $sent(), static fn( $s ) => 'alt' === $s['task'] ), 'image' );
$check( 'pictures are sent at 1,024 pixels or less', 4 === count( $sizes ) && max( $sizes ) <= 1024 && min( $sizes ) > 0, $sizes );
$big = get_post_thumbnail_id( $posts[0] );
$ajax( [ 'op' => 'save', 'task' => 'alt', 'items' => [ $big => 'A flooded street in "Old Town"' ] ] );
wp_cache_flush();
$check( 'alt text is saved on the picture', 'A flooded street in "Old Town"' === get_post_meta( $big, '_wp_attachment_image_alt', true ) );
wp_update_post( wp_slash( [ 'ID' => $posts[1], 'post_content' => $html_before . "\n<!-- wp:image {\"id\":{$big}} -->\n<figure class=\"wp-block-image\"><img src=\"" . wp_get_attachment_url( $big ) . "\" alt=\"\" class=\"wp-image-{$big}\"/></figure>\n<!-- /wp:image -->" ] ) );
$check( 'a picture in a post keeps its empty alt while the setting is off', (bool) preg_match( "~<img[^>]*alt=\"\"[^>]*wp-image-{$big}~", $http( '../?p=' . $posts[1] ) ) );
$o = get_option( Options::OPTION, [] );
update_option( Options::OPTION, array_replace_recursive( is_array( $o ) ? $o : [], [ 'media' => [ 'fill_alt' => true ] ] ) );
$front = $http( '../?p=' . $posts[1] );
$check( 'and shows the library’s once it is on', (bool) preg_match( "~<img[^>]*alt=\"A flooded street in &quot;Old Town&quot;\"[^>]*wp-image-{$big}~", $front ), strstr( $front, "wp-image-{$big}" ) );

// --- Categories -----------------------------------------------------------------------------
$ids = $ajax( [ 'op' => 'start', 'task' => 'category', 'count' => 10 ] )['data']['ids'];
$check( 'categories with posts, biggest first', [ $cats['Storms'], $cats['City &amp; Council'] ] === array_slice( $ids, 0, 2 ) && in_array( $cats['Storm'], $ids, true ) && ! in_array( $cats['Empty one'], $ids, true ), $ids );
foreach ( $ids as $id ) {
	$last = $ajax( [ 'op' => 'run', 'task' => 'category', 'id' => $id ] )['data'];
}
$asked = implode( "\n", array_column( array_filter( $sent(), static fn( $s ) => 'description' === $s['task'] ), 'text' ) );
$check( 'a category’s headlines leave out the hidden post', str_contains( $asked, get_post( $posts[3] )->post_title ) && ! str_contains( $asked, 'Kept out of search' ), $asked );
$ajax( [ 'op' => 'save', 'task' => 'category', 'items' => [ $cats['Storms'] => 'Storms, floods and who pays.' ] ] );
$check( 'the category page has it as its description', str_contains( $http( '../?cat=' . $cats['Storms'] ), '<meta name="description" content="Storms, floods and who pays.' ) );
$merge = $ajax( [ 'op' => 'merge' ] );
$check( 'merge suggestions name real categories only', str_contains( $merge['data']['html'] ?? '', 'Singular and plural' ) && ! str_contains( $merge['data']['html'], '424242' ), $merge );
$check( 'and are still there after a reload', str_contains( $screen( 'category' ), 'Singular and plural' ) );
$check( 'no category was merged', 5 === (int) wp_count_terms( [ 'taxonomy' => 'category', 'hide_empty' => false ] ) ); // With WordPress's own first one.
$ajax( [ 'op' => 'dismiss', 'id' => $cats['Storms'] ] );
$check( 'a dismissed one goes', ! str_contains( $screen( 'category' ), 'Singular and plural' ) );

// --- Internal links ----------------------------------------------------------------------------
$check( 'links are off until turned on', false === $ajax( [ 'op' => 'start', 'task' => 'links', 'count' => 10 ] )['success'] );
$setup( [ 'links' => '1', 'models' => [ 'links' => 'openai:gpt-6.2-sol' ] ] );
$ids = $ajax( [ 'op' => 'start', 'task' => 'links', 'count' => 10 ] )['data']['ids'];
$check( 'posts without an internal link', in_array( $posts[3], $ids, true ) && ! in_array( $secret, $ids, true ), $ids );
$last = $ajax( [ 'op' => 'run', 'task' => 'links', 'id' => $posts[3] ] )['data'];
$asked = $sent();
$asked = end( $asked );
$check( 'suggestions, from ChatGPT this time', 'draft' === $last['state'] && ! $asked['claude'] && str_contains( $last['html'], '<mark>storm damage</mark>' ), $last );
$check( 'the hidden post is not on the list', ! str_contains( $asked['text'], 'Kept out of search' ) );
$modified = $fresh( $posts[3] )->post_modified;
$got      = $ajax( [ 'op' => 'save', 'task' => 'links', 'items' => [ $posts[3] => [ 0 ] ] ] );
$after    = $fresh( $posts[3] );
$check( 'one link is added and nothing else changes', $html_before === preg_replace( '~<a href="[^"]+">(.*?)</a>~', '$1', $after->post_content ) && 1 === substr_count( $after->post_content, '<a ' ), $got );
$check( 'the script in the post survives', str_contains( $after->post_content, '<script>var embed = 1;</script>' ) );
$check( 'its modified date stays, and there is a revision', $modified === $after->post_modified && count( wp_get_post_revisions( $posts[3] ) ) > 0 );

// --- Undo -----------------------------------------------------------------------------------------
preg_match_all( '/data-key="([a-f0-9]+)"/', $screen( 'saved' ), $m );
$check( 'four saved things are listed', 4 === count( $m[1] ), $m[1] );
foreach ( $m[1] as $key ) {
	$ajax( [ 'op' => 'undo', 'key' => $key ] );
}
wp_cache_flush();
$check( 'undo takes all four back', $html_before === $fresh( $posts[3] )->post_content && '' === $fresh( $posts[3] )->post_excerpt && '' === get_post_meta( $big, '_wp_attachment_image_alt', true ) && '' === get_term_meta( $cats['Storms'], '_heirloom_seo_desc', true ) );
$check( 'a second undo says so', false === $ajax( [ 'op' => 'undo', 'key' => $m[1][0] ?? 'x' ] )['success'] );

// --- Trouble -----------------------------------------------------------------------------------------
$ajax( [ 'op' => 'again', 'task' => 'excerpt' ] );
$one = $posts[2];
update_option( 'fake_ai_mode', 'credit' );
$got = $ajax( [ 'op' => 'run', 'task' => 'excerpt', 'id' => $one ] );
$check( 'no credit ends the run, in words', false === $got['success'] && str_contains( $got['data']['message'], 'no credit left' ), $got );
update_option( 'fake_ai_mode', 'down' );
$got = $ajax( [ 'op' => 'run', 'task' => 'excerpt', 'id' => $one ] );
$check( 'a timeout fails one item, which stays in line', 'failed' === $got['data']['state'] && in_array( $one, $ajax( [ 'op' => 'start', 'task' => 'excerpt', 'count' => 10 ] )['data']['ids'], true ), $got );
update_option( 'fake_ai_mode', 'refuse' );
$got = $ajax( [ 'op' => 'run', 'task' => 'excerpt', 'id' => $one ] );
$check( 'a refusal is passed over', 'failed' === $got['data']['state'] && ! in_array( $one, $ajax( [ 'op' => 'start', 'task' => 'excerpt', 'count' => 10 ] )['data']['ids'], true ) );
delete_option( 'fake_ai_mode' );
wp_cache_flush();
$spent = (int) get_option( 'heirloom_seo_ai_spent_' . gmdate( 'Y_m' ) );
$check( 'what it cost is counted', $spent > 3000, (string) $spent );
$check( 'and shown', str_contains( $screen( 'setup' ), 'Spent this month' ) );

$debug = dirname( ABSPATH ) . '/debug.log';
$check( 'no PHP notices', ! is_file( $debug ) || ! preg_match_all( '~heirloom-seo/(?:src|heirloom)~', (string) file_get_contents( $debug ) ), is_file( $debug ) ? substr( (string) file_get_contents( $debug ), 0, 1500 ) : '' );
echo $fails ? "E2E FAILED ({$fails})\n" : "E2E ALL PASS\n";
