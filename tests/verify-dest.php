<?php
/** wp eval-file [pending]. Asserts the imported content works on the destination. */
global $wpdb;
$fail = 0; $n = 0;
$ok = function ( $name, $cond, $info = null ) use ( &$fail, &$n ) { ++$n; if ( ! $cond ) { ++$fail; echo "FAIL $name " . wp_json_encode( $info, 320 ) . "\n"; } };
$file = fn( $id ) => $id ? preg_replace( '/-\d+(?=\.jpg)/', '', basename( (string) get_attached_file( (int) $id ) ) ) : null; // hero-1.jpg => hero.jpg
$books = get_posts( array( 'post_type' => 'book', 'post_status' => 'any', 'numberposts' => -1 ) );
$ok( 'post type registered here', post_type_exists( 'book' ) && taxonomy_exists( 'genre' ) );
$ok( 'three books', 3 === count( $books ), count( $books ) );
$by = array_column( $books, null, 'post_name' );
$a  = $by['book-a'] ?? null; $b = $by['book-b'] ?? null; $c = $by['book-c'] ?? null;
if ( ! $a || ! $b || ! $c ) { echo "FAIL books missing\n"; exit( 1 ); }
$m = fn( $k ) => get_post_meta( $a->ID, $k, true );
$about = get_page_by_path( 'about' );

$ok( 'title', 'Book "A" \\ é 漢' === $a->post_title, $a->post_title );
$ok( 'date', '2023-05-06 07:08:09' === $a->post_date );
$ok( 'status', 'publish' === $a->post_status && 'draft' === $b->post_status );
$ok( 'parent created later', $a->post_parent === $c->ID );
$ok( 'author by slug', 'robert' === get_userdata( $a->post_author )->user_login );
$ok( 'unknown author falls back', 'admin' === get_userdata( $b->post_author )->user_login );
$ok( 'featured image', 'hero.jpg' === $file( get_post_thumbnail_id( $a ) ), $file( get_post_thumbnail_id( $a ) ) );
$ok( 'clashing file not reused', 'Local hero' !== get_the_title( get_post_thumbnail_id( $a ) ) && 1200 === wp_get_attachment_metadata( get_post_thumbnail_id( $a ) )['width'] );
$ok( 'alt text with quotes and slash', 'alt "hero.jpg" \\ x' === get_post_meta( get_post_thumbnail_id( $a ), '_wp_attachment_image_alt', true ) );
$ok( 'same upload folder', 0 === strpos( get_post_meta( get_post_thumbnail_id( $a ), '_wp_attached_file', true ), '2024/03/' ) );

preg_match_all( '/<!-- wp:([\w\/-]+) ({.*?}) \/?-->/', $a->post_content, $t, PREG_SET_ORDER );
$blocks = array();
foreach ( $t as $x ) { $blocks[ $x[1] ][] = json_decode( $x[2], true ); }
$ok( 'image block id', 'inline.jpg' === $file( $blocks['image'][0]['id'] ) );
$ok( 'gallery image id', 'gal1.jpg' === $file( $blocks['image'][1]['id'] ) );
$ok( 'cover id', 'cover.jpg' === $file( $blocks['cover'][0]['id'] ) );
$ok( 'empty style object kept', false !== strpos( $a->post_content, '"style":{}' ) );
$ok( 'synced pattern', 'Pattern' === get_the_title( $blocks['block'][0]['ref'] ) );
$ok( 'acf block image', 'blockacf.jpg' === $file( $blocks['acf/hero'][0]['data']['bi'] ) );
$ok( 'acf block number untouched', $blocks['acf/hero'][0]['data']['n'] !== $blocks['acf/hero'][0]['data']['bi'] );
$ok( 'image class', false !== strpos( $a->post_content, 'wp-image-' . $blocks['image'][0]['id'] . '"' ) );
preg_match( '/\[gallery ids="(\d+),(\d+)"\]/', $a->post_content, $g );
$ok( 'gallery shortcode', 'gal1.jpg' === $file( $g[1] ) && 'gal2.jpg' === $file( $g[2] ) );
$ok( 'backslashes', false !== strpos( $a->post_content, 'C:\\path\\new' ) );
$ok( 'internal links', false !== strpos( $a->post_content, home_url( '/about/' ) ) && false !== strpos( $a->post_content, home_url( "/?page_id=$about->ID" ) ) );
$ok( 'external link', false !== strpos( $a->post_content, 'https://elsewhere.test/x' ) );
preg_match_all( '~<img[^>]+src="([^"]+)"~', $a->post_content, $src );
foreach ( $src[1] as $u ) {
	$p = str_replace( wp_get_upload_dir()['baseurl'], wp_get_upload_dir()['basedir'], $u );
	$ok( "img file exists: $u", is_file( $p ) );
}
$ok( 'medium size kept', (bool) preg_match( '/inline-300x200\.jpg/', $a->post_content ) );

$ok( 'acf image', 'acfimg.jpg' === $file( $m( 'pic_x' ) ) );
$ok( 'acf gallery', array( 'gal1.jpg', 'gal2.jpg' ) === array_map( $file, (array) $m( 'shots' ) ), $m( 'shots' ) );
$ok( 'acf relationship', array( $b->ID, $c->ID ) === array_map( 'intval', (array) $m( 'related' ) ), $m( 'related' ) );
$ok( 'acf taxonomy', 'Only via field' === get_term( (int) $m( 'extra' ) )->name );
$ok( 'acf user', 'robert' === get_userdata( (int) $m( 'editor' ) )->user_login );
$ok( 'acf wysiwyg', false !== strpos( $m( 'body' ), wp_get_upload_dir()['baseurl'] ) );
$ok( 'acf link', home_url( '/about/' ) === $m( 'more' )['url'] );
$ok( 'acf repeater', 'rep1.jpg' === $file( $m( 'rows_0_img_y' ) ) && 'rep2.jpg' === $file( $m( 'rows_1_img_y' ) ) && 'back\\slash "q"' === $m( 'rows_0_txt' ) );
$ok( 'acf flexible', 'rep1.jpg' === $file( $m( 'flex_0_fi' ) ) );
$ok( 'number field left alone', $m( 'photo' ) === $m( 'plain_number' ) && (int) $m( 'photo' ) > 0 );
if ( function_exists( 'acf_get_field_group' ) ) {
$ok( 'acf field group arrived', (bool) acf_get_field_group( 'group_book' ) && 10 === count( acf_get_fields( 'group_book' ) ), count( (array) acf_get_fields( 'group_book' ) ) );
$ok( 'acf api reads image', is_array( $f = get_field( 'pic_x', $a->ID ) ) && 'acfimg.jpg' === $f['filename'], get_field( 'pic_x', $a->ID ) );
$rows = get_field( 'rows', $a->ID );
$ok( 'acf api reads repeater', is_array( $rows ) && 2 === count( $rows ) );
}

$e = json_decode( $m( '_elementor_data' ), true );
$ok( 'elementor', $e && 'elem.jpg' === $file( $e[0]['settings']['image']['id'] ) && 'say "hi" \\ é' === $e[0]['settings']['caption'] && '7654321' === $e[0]['id'] && 0 === strpos( $e[0]['settings']['image']['url'], home_url() ), $e );
$bb = $m( '_fl_builder_data' );
$ok( 'beaver builder', is_object( $bb['n1'] ) && 'bb.jpg' === $file( $bb['n1']->settings->photo ) && 0 === strpos( $bb['n1']->settings->photo_src, home_url() ) && 'a\\b' === $bb['n1']->settings->text, $bb );
$ok( 'meta box images', array( 'mb.jpg', 'mb2.jpg' ) === array_map( $file, get_post_meta( $a->ID, 'mb_pictures_x' ) ) );
$ok( 'meta box post', (int) $m( 'mb_linked' ) === $about->ID );
if ( function_exists( 'pods' ) ) {
	$pf = pods( 'book', $a->ID )->field( 'podfile' );
	$ok( 'pods api reads file', is_array( $pf ) && 'pods.jpg' === $file( $pf['ID'] ?? $pf[0]['ID'] ?? 0 ), $pf );
}
$ok( 'pods file', 'pods.jpg' === $file( is_array( $m( 'podfile' ) ) ? ( $m( 'podfile' )['ID'] ?? 0 ) : $m( 'podfile' ) ), $m( 'podfile' ) );
$ok( 'guessed key', 'guess.jpg' === $file( $m( 'side_image_id' ) ) );
$ok( 'declared key', 'custom.jpg' === $file( $m( 'weird_key' ) ) );

$sci = get_the_terms( $a, 'genre' );
$ok( 'term and its parent', $sci && 'Sci-Fi' === $sci[0]->name && 'Fiction' === get_term( $sci[0]->parent )->name );
$ok( 'term image', $sci && 'termimg.jpg' === $file( get_term_meta( $sci[0]->term_id, 'thumbnail_id', true ) ) );
$ok( 'term description link', false !== strpos( get_term_by( 'slug', 'fiction', 'genre' )->description, home_url() ) );
$ok( 'term count', $sci && 1 === (int) $sci[0]->count, $sci[0]->count ?? null );
$cm = get_comments( array( 'post_id' => $a->ID, 'order' => 'ASC', 'orderby' => 'comment_ID' ) );
$ok( 'comments threaded', 2 === count( $cm ) && (int) $cm[1]->comment_parent === (int) $cm[0]->comment_ID && 2 === (int) $a->comment_count );
$menus = array_values( array_filter( wp_get_nav_menus(), fn( $x ) => 0 === strpos( $x->name, 'Main (imported' ) ) );
$items = $menus ? wp_get_nav_menu_items( $menus[0]->term_id ) : array();
$ok( 'menu', 2 === count( $items ) && (int) $items[0]->object_id === $about->ID && (int) $items[1]->object_id === $sci[0]->term_id && (int) $items[1]->menu_item_parent === $items[0]->ID, count( $items ) );
$inl = get_post( $blocks['image'][0]['id'] );
$ok( 'attachment parent', $inl && $inl->post_parent === $a->ID && 'caption inline.jpg' === $inl->post_excerpt );
$big = $wpdb->get_var( "SELECT meta_value FROM $wpdb->postmeta WHERE meta_key='_wp_attached_file' AND meta_value LIKE '%big%'" );
$ok( 'big image rescaled from the original', '2024/03/big-scaled.jpg' === $big && false !== strpos( $a->post_content, 'big-scaled.jpg' ), $big );

$ok( 'pending items', (int) ( $args[0] ?? 0 ) === (int) $wpdb->get_var( "SELECT (SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key='_wpce_pending') + (SELECT COUNT(*) FROM $wpdb->termmeta WHERE meta_key='_wpce_pending')" ) );
$ok( 'no source URL left in imported posts', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_content LIKE '%localhost:18081%'" ) );
$left = $wpdb->get_col( "SELECT meta_key FROM $wpdb->postmeta WHERE meta_value LIKE '%localhost:18081%' OR meta_value LIKE '%localhost:\\\\\\\\/%18081%'" );
$ok( 'no source URL left in meta', ! $left, $left );
$dupes = $wpdb->get_col( "SELECT meta_value FROM $wpdb->postmeta WHERE meta_key='_wpce_source' GROUP BY meta_value HAVING COUNT(*) > 1" );
$ok( 'no duplicates', ! $dupes, $dupes );
echo $fail ? "$fail of $n failed\n" : "OK, $n checks\n";
exit( $fail ? 1 : 0 );
