<?php
/** wp eval-file, on edgesrc: awkward edits between two exports. */
require __DIR__ . '/edge-lib.php';
global $wpdb;
$set = fn( $title, $data ) => $wpdb->update( $wpdb->posts, $data, array( 'ID' => T::id( $title, 'page' ) ) );
$set( 'Alpha', array( 'post_name' => 'beta' ) );
$set( 'Beta', array( 'post_name' => 'alpha' ) );
$set( 'Clash', array( 'post_parent' => 0 ) );
$set( 'Docs', array( 'post_parent' => T::id( 'Clash', 'page' ), 'post_content' => 'moved' ) );
$calm = get_term_by( 'name', 'Calm', 'mood' );
$very = get_term_by( 'name', 'Very calm', 'mood' );
$wpdb->update( $wpdb->term_taxonomy, array( 'parent' => 0 ), array( 'term_id' => $very->term_id ) );
$wpdb->update( $wpdb->term_taxonomy, array( 'parent' => $very->term_id ), array( 'term_id' => $calm->term_id ) );
$wpdb->update( $wpdb->terms, array( 'name' => 'Extremely calm' ), array( 'term_id' => $very->term_id ) );
unstick_post( T::id( 'Sticky one' ) );
$c = get_comments( array( 'post_id' => T::id( 'Sticky one' ), 'search' => 'Second' ) )[0];
$wpdb->update( $wpdb->comments, array( 'comment_content' => 'Second, edited' ), array( 'comment_ID' => $c->comment_ID ) );
imagepng( imagecreatetruecolor( 500, 500 ), get_attached_file( T::id( 'swapme' ) ) );
wp_cache_flush();
echo "changed\n";
