<?php
/** wp eval-file. Edits made at the source between two exports. */
$a = get_page_by_path( 'book-c/book-a', OBJECT, 'book' );
$t = fn( $title ) => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT ID FROM {$GLOBALS['wpdb']->posts} WHERE post_type='attachment' AND post_title=%s", $title ) );
wp_update_post( array( 'ID' => $a->ID, 'post_title' => 'Book A v2' ) );
set_post_thumbnail( $a->ID, $t( 'gal1.jpg' ) );
delete_post_meta( $a->ID, 'side_image_id' );
update_field( 'field_gal', array( $t( 'gal2.jpg' ) ), $a->ID );
$f = get_attached_file( $t( 'acfimg.jpg' ) ); // Same attachment, new picture.
imagejpeg( imagecreatetruecolor( 640, 480 ), $f );
wp_insert_post( array( 'post_type' => 'book', 'post_title' => 'Book D', 'post_name' => 'book-d', 'post_status' => 'publish' ) );
echo "changed\n";
