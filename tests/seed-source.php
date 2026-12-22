<?php
/** wp eval-file. Builds content holding every kind of reference the plugin claims to handle. */
require_once ABSPATH . 'wp-admin/includes/image.php';
$img = function ( $name, $rgb, $w = 1200, $h = 800, $parent = 0 ) {
	$im = imagecreatetruecolor( $w, $h );
	imagefill( $im, 0, 0, imagecolorallocate( $im, ...$rgb ) );
	$up = wp_upload_dir( '2024/03' );
	$f  = $up['path'] . '/' . wp_unique_filename( $up['path'], $name );
	imagejpeg( $im, $f, 60 );
	$id = wp_insert_attachment( array( 'post_title' => $name, 'post_mime_type' => 'image/jpeg', 'post_excerpt' => "caption $name" ), $f, $parent );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $f ) );
	update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( "alt \"$name\" \\ x" ) );
	return $id;
};
$i = array();
foreach ( array( 'hero', 'inline', 'gal1', 'gal2', 'acfimg', 'rep1', 'rep2', 'elem', 'bb', 'mb', 'mb2', 'termimg', 'guess', 'custom', 'cover', 'pods', 'blockacf', 'old' ) as $n => $name ) {
	$i[ $name ] = $img( "$name.jpg", array( $n * 12, 80, 200 - $n * 9 ) );
}
$i['big'] = $img( 'big.jpg', array( 9, 9, 9 ), 3000, 2000 ); // Gets a -scaled copy.
$img( 'unused.jpg', array( 1, 2, 3 ) );
$url  = fn( $n, $size = 'full' ) => wp_get_attachment_image_url( $i[ $n ], $size );
$home = home_url();

$bob = wp_insert_user( array( 'user_login' => 'secret-login', 'user_nicename' => 'bob', 'user_email' => 'bob@example.com', 'user_pass' => 'x', 'role' => 'author' ) );
$eve = wp_insert_user( array( 'user_login' => 'eve', 'user_email' => 'eve@example.com', 'user_pass' => 'x', 'role' => 'author' ) );

$fic = wp_insert_term( 'Fiction', 'genre', array( 'description' => "See $home/about/" ) )['term_id'];
$sci = wp_insert_term( 'Sci-Fi', 'genre', array( 'parent' => $fic ) )['term_id'];
$oth = wp_insert_term( 'Only via field', 'genre' )['term_id'];
update_term_meta( $sci, 'thumbnail_id', $i['termimg'] );

// ACF: definitions live in the database, so they must travel too.
$f = fn( $k, $n, $t, $x = array() ) => array( 'key' => "field_$k", 'name' => $n, 'label' => $n, 'type' => $t ) + $x;
acf_import_field_group( array(
	'key' => 'group_book', 'title' => 'Book fields', 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'book' ) ) ),
	'fields' => array(
		$f( 'pic', 'pic_x', 'image' ), $f( 'gal', 'shots', 'gallery' ), $f( 'rel', 'related', 'relationship' ), $f( 'tax', 'extra', 'taxonomy', array( 'taxonomy' => 'genre', 'field_type' => 'select' ) ),
		$f( 'usr', 'editor', 'user' ), $f( 'num', 'photo', 'number' ), $f( 'wys', 'body', 'wysiwyg' ), $f( 'lnk', 'more', 'link' ),
		$f( 'rep', 'rows', 'repeater', array( 'sub_fields' => array( $f( 'rimg', 'img_y', 'image' ), $f( 'rtxt', 'txt', 'text' ) ) ) ),
		$f( 'flx', 'flex', 'flexible_content', array( 'layouts' => array( 'layout_a' => array( 'key' => 'layout_a', 'name' => 'a', 'label' => 'A', 'sub_fields' => array( $f( 'fimg', 'fi', 'image' ) ) ) ) ) ),
	),
) );
acf_get_store( 'fields' )->reset(); acf_get_store( 'field-groups' )->reset();

// Pods.
pods_api()->save_pod( array( 'name' => 'book', 'type' => 'post_type', 'object' => 'book', 'storage' => 'meta', 'create_extend' => 'extend', 'extend_pod_type' => 'post_type', 'extend_post_type' => 'book' ) );
pods_api()->save_field( array( 'pod' => 'book', 'name' => 'podfile', 'label' => 'podfile', 'type' => 'file' ) );

$about   = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'About', 'post_name' => 'about', 'post_status' => 'publish', 'post_content' => 'About us' ) );
$pattern = wp_insert_post( array( 'post_type' => 'wp_block', 'post_title' => 'Pattern', 'post_status' => 'publish', 'post_content' => '<!-- wp:paragraph --><p>Synced</p><!-- /wp:paragraph -->' ) );
$ids     = array();
$mk      = function ( $args ) { return wp_insert_post( wp_slash( $args + array( 'post_type' => 'book', 'post_status' => 'publish' ) ) ); };

// "Related" is created last, so A refers to a higher ID and parent order is not ID order.
$a = $mk( array( 'post_title' => 'Book "A" \\ é 漢', 'post_name' => 'book-a', 'post_author' => $bob, 'post_date' => '2023-05-06 07:08:09' ) );
$b = $mk( array( 'post_title' => 'Book B draft', 'post_name' => 'book-b', 'post_status' => 'draft', 'post_author' => $eve ) );
$c = $mk( array( 'post_title' => 'Book C', 'post_name' => 'book-c' ) );
wp_update_post( array( 'ID' => $a, 'post_parent' => $c ) );
wp_update_post( array( 'ID' => $i['inline'], 'post_parent' => $a ) );

$content = "<!-- wp:image {\"id\":{$i['inline']},\"sizeSlug\":\"medium\",\"style\":{}} -->\n<figure class=\"wp-block-image\"><img src=\"{$url( 'inline', 'medium' )}\" alt=\"\" class=\"wp-image-{$i['inline']}\"/></figure>\n<!-- /wp:image -->\n\n"
	. "<!-- wp:gallery {\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery\"><!-- wp:image {\"id\":{$i['gal1']}} -->\n<figure class=\"wp-block-image\"><img src=\"{$url( 'gal1' )}\" class=\"wp-image-{$i['gal1']}\"/></figure>\n<!-- /wp:image --></figure>\n<!-- /wp:gallery -->\n\n"
	. "<!-- wp:cover {\"url\":\"{$url( 'cover' )}\",\"id\":{$i['cover']},\"dimRatio\":50} -->\n<div class=\"wp-block-cover\"><img class=\"wp-block-cover__image-background wp-image-{$i['cover']}\" src=\"{$url( 'cover' )}\"/></div>\n<!-- /wp:cover -->\n\n"
	. "<!-- wp:block {\"ref\":$pattern} /-->\n\n"
	. "<!-- wp:acf/hero {\"name\":\"acf/hero\",\"data\":{\"bi\":{$i['blockacf']},\"_bi\":\"field_pic\",\"n\":{$i['blockacf']},\"_n\":\"field_num\"}} /-->\n\n"
	. "[gallery ids=\"{$i['gal1']},{$i['gal2']}\"]\n<a href=\"$home/about/\">About</a> <a href=\"$home/?page_id=$about\">q</a> <a href=\"https://elsewhere.test/x\">x</a>\n<img src=\"{$url( 'big' )}\"> C:\\path\\new";
wp_update_post( wp_slash( array( 'ID' => $a, 'post_content' => $content, 'post_excerpt' => 'Ex' ) ) );

set_post_thumbnail( $a, $i['hero'] );
wp_set_object_terms( $a, array( $sci ), 'genre' );
update_field( 'field_pic', $i['acfimg'], $a );
update_field( 'field_gal', array( $i['gal1'], $i['gal2'] ), $a );
update_field( 'field_rel', array( $b, $c ), $a );
update_field( 'field_tax', $oth, $a );
update_field( 'field_usr', $bob, $a );
update_field( 'field_num', $i['hero'], $a ); // A plain number that equals an attachment ID.
update_field( 'field_wys', "<p><img class=\"wp-image-{$i['old']}\" src=\"{$url( 'old' )}\"></p>", $a );
update_field( 'field_lnk', array( 'title' => 'x', 'url' => "$home/about/", 'target' => '' ), $a );
update_field( 'field_rep', array( array( 'field_rimg' => $i['rep1'], 'field_rtxt' => wp_slash( 'back\\slash "q"' ) ), array( 'field_rimg' => $i['rep2'], 'field_rtxt' => 'two' ) ), $a );
update_field( 'field_flx', array( array( 'acf_fc_layout' => 'a', 'field_fimg' => $i['rep1'] ) ), $a );

update_post_meta( $a, '_elementor_edit_mode', 'builder' );
update_post_meta( $a, '_elementor_data', wp_slash( wp_json_encode( array( array( 'id' => '7654321', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array( 'image' => array( 'url' => $url( 'elem' ), 'id' => $i['elem'] ), 'caption' => 'say "hi" \\ é' ) ) ) ) ) );
$node = (object) array( 'node' => 'n1', 'type' => 'module', 'settings' => (object) array( 'type' => 'photo', 'photo' => $i['bb'], 'photo_src' => $url( 'bb' ), 'text' => 'a\\b' ) );
global $wpdb;
$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $a, 'meta_key' => '_fl_builder_data', 'meta_value' => serialize( array( 'n1' => $node ) ) ) );
add_post_meta( $a, 'mb_pictures_x', $i['mb'] );
add_post_meta( $a, 'mb_pictures_x', $i['mb2'] );
update_post_meta( $a, 'mb_linked', $about );
update_post_meta( $a, 'side_image_id', $i['guess'] );
update_post_meta( $a, 'weird_key', $i['custom'] );
update_post_meta( $a, 'plain_number', $i['hero'] );
update_option( 'wpce_meta_keys', 'weird_key = image' );
wp_cache_flush();
pods( 'book', $a )->save( 'podfile', $i['pods'] );

$c1 = wp_insert_comment( array( 'comment_post_ID' => $a, 'comment_content' => 'First', 'comment_author' => 'Bob', 'comment_author_email' => 'bob@example.com', 'user_id' => $bob, 'comment_approved' => 1, 'comment_author_IP' => '203.0.113.9', 'comment_agent' => 'SecretAgent' ) );
add_comment_meta( $c1, 'akismet_as_submitted', array( 'email' => 'bob@example.com' ) );
wp_insert_comment( array( 'comment_post_ID' => $a, 'comment_content' => 'SecretPending', 'comment_approved' => 0 ) );
wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Locked', 'post_status' => 'publish', 'post_password' => 'SecretPassword', 'post_content' => 'SecretBody' ) );
wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'SecretDraft', 'post_status' => 'draft' ) );
wp_insert_comment( array( 'comment_post_ID' => $a, 'comment_content' => 'Reply', 'comment_author' => 'X', 'comment_parent' => $c1, 'comment_approved' => 1 ) );

$menu = wp_create_nav_menu( 'Main' );
$m1   = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'About', 'menu-item-object' => 'page', 'menu-item-object-id' => $about, 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Sci', 'menu-item-object' => 'genre', 'menu-item-object-id' => $sci, 'menu-item-type' => 'taxonomy', 'menu-item-parent-id' => $m1, 'menu-item-status' => 'publish' ) );
echo "seeded\n";
