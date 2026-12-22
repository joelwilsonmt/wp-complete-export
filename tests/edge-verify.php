<?php
/** wp eval-file edge-verify.php <stage>, on edgedst. */
require __DIR__ . '/edge-lib.php';
global $wpdb;
$count  = fn( $type ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s AND ID IN (SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_wpce_source')", $type ) );
$titles = fn() => $wpdb->get_col( "SELECT post_title FROM $wpdb->posts WHERE post_type = 'attachment' ORDER BY post_title" );
$news   = get_term_by( 'slug', 'news', 'category' );
T::is( 'local term keeps its name and text', array( $news->name, $news->description ), array( 'Local news', 'Local text' ) );

if ( 'pages' === $args[0] ) {
	T::is( 'only pages came', array( $count( 'post' ), $count( 'vault' ), $count( 'shop_coupon' ) ), array( 0, 0, 0 ) );
	T::is( 'only the media pages use', $titles(), array( 'incaption', 'photo', 'swapme' ) );
	T::ok( 'unselected types are not registered', ! post_type_exists( 'vault' ) && ! taxonomy_exists( 'secretgenre' ) );
	T::ok( 'their terms are left out', ! $wpdb->get_var( "SELECT 1 FROM $wpdb->terms WHERE name IN ('SG term','Red')" ) );
	$pics = T::post( 'Pictures' );
	T::is( 'taxonomy reached through a field only', get_term( (int) get_post_meta( $pics->ID, 'shade_ref', true ) )->name ?? null, 'Teal' );
	T::is( 'a number that is not an image stays', get_post_meta( $pics->ID, 'logo_image', true ), '777777' );
	T::is( 'a number that is not a post stays', get_post_meta( $pics->ID, 'template_id', true ), '888888' );
	T::ok( 'image without a file is cleared', ! get_post_meta( $pics->ID, 'gone_image', true ) );
	T::ok( 'caption links to the new file', false !== strpos( T::post( 'photo' )->post_excerpt, wp_get_attachment_url( T::id( 'incaption' ) ) ) );
	T::is( 'attachment slug', T::post( 'photo' )->post_name, 'photo' );
	$kid = T::post( 'Clash' );
	T::is( 'child page keeps a slug used elsewhere', array( $kid->post_name, get_post( $kid->post_parent )->post_title ), array( 'clash', 'Docs' ) );
	T::ok( 'WP-CLI keeps iframes', false !== strpos( T::post( 'Beta' )->post_content, '<iframe' ) );
}

if ( 'draft' === $args[0] ) {
	$p = T::post( 'Sticky one' );
	T::is( 'arrives as a draft', $p->post_status, 'draft' );
	T::is( 'without comments', (int) get_comments( array( 'post_id' => $p->ID, 'count' => true, 'status' => 'all' ) ), 0 );
	T::is( 'chosen author', get_userdata( $p->post_author )->user_login, 'editor1' );
	T::ok( 'links left alone', false !== strpos( $p->post_content, 'http://localhost:18084/?cat=' ) );
	T::ok( 'types not registered', ! isset( get_option( 'wpce_registered' )['post_types']['vault'] ) );
	unstick_post( $p->ID );
	wp_delete_post( $p->ID, true ); // The next stage imports it with everything switched on.
	wp_delete_post( T::id( 'SecretDraft', 'post' ), true );
	wp_delete_post( T::id( 'Hello world!', 'post' ), true );
	$hello = $wpdb->get_col( "SELECT p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '_wpce_source' WHERE post_type = 'post'" );
	array_map( fn( $id ) => wp_delete_post( (int) $id, true ), $hello );
}

if ( 'all' === $args[0] ) {
	$p = T::post( 'Sticky one' );
	T::is( 'slug', $p->post_name, 'sticky-one' );
	T::ok( 'sticky', is_sticky( $p->ID ) );
	T::ok( 'category, tag and custom term', has_term( 'news', 'category', $p ) && has_term( 'Red', 'post_tag', $p ) && has_term( 'Very calm', 'mood', $p ) );
	$old = 'http://localhost:18084/?p=';
	T::is( 'links to a post that was not exported stay on the source site', substr_count( $p->post_content, $old ), 2 );
	T::ok( 'relative link with an ID', false !== strpos( $p->post_content, home_url( '/?page_id=' . T::id( 'Docs', 'page' ) ) ) );
	T::ok( 'category link', false !== strpos( $p->post_content, home_url( "/?cat=$news->term_id" ) ) );
	$cm = get_comments( array( 'post_id' => $p->ID, 'orderby' => 'comment_ID', 'order' => 'ASC' ) );
	T::is( 'comments cleaned', array( count( $cm ), strpos( $cm[0]->comment_content, '<script' ), $cm[0]->comment_author_url ), array( 2, false, '' ) );
	$calm = get_term_by( 'name', 'Calm', 'mood' );
	T::ok( 'term description keeps its HTML', 0 === strpos( $calm->description, '<h2>Big</h2>' ), $calm->description );
	$coupon = T::post( 'SAVE10' );
	T::is( 'coupon limited by email is a draft', $coupon->post_status, 'draft' );
	T::is( 'coupon products', get_post_meta( $coupon->ID, 'product_ids', true ), T::id( 'Docs', 'page' ) . ',' . T::id( 'Clash', 'page' ) );
	T::is( 'coupon categories', array_map( 'intval', get_post_meta( $coupon->ID, 'product_categories', true ) ), array( $news->term_id ) );
	T::ok( 'coupon usage does not travel', ! metadata_exists( 'post', $coupon->ID, '_used_by' ) && ! metadata_exists( 'post', $coupon->ID, 'usage_count' ) );
	$o = get_post_type_object( 'vault' );
	T::is( 'restricted type is for administrators only', array( $o->cap->edit_posts, $o->show_in_rest ), array( 'manage_options', false ) );
	T::ok( 'and editors cannot open its posts', ! user_can( get_user_by( 'login', 'editor1' ), 'edit_post', T::id( 'Vault doc' ) ) && user_can( 1, 'edit_post', T::id( 'Vault doc' ) ) );
}

if ( 'update' === $args[0] ) {
	T::is( 'swapped slugs', array( T::post( 'Alpha' )->post_name, T::post( 'Beta' )->post_name ), array( 'beta', 'alpha' ) );
	$docs = T::post( 'Docs', 'page' );
	$kid  = T::post( 'Clash', 'page' );
	T::is( 'swapped parent and child', array( $docs->post_parent, $kid->post_parent ), array( $kid->ID, 0 ) );
	$calm = get_term_by( 'name', 'Calm', 'mood' );
	$very = get_term_by( 'slug', 'very-calm', 'mood' );
	T::is( 'swapped terms', array( $calm->parent, $very->parent ), array( $very->term_id, 0 ) );
	T::is( 'renamed term', $very->name, 'Extremely calm' );
	$p = T::post( 'Sticky one' );
	T::is( 'term description is rewritten', $calm->description, '<h2>Big</h2><a href="' . home_url( '/kid/' ) . '">k</a>' );
	T::ok( 'categories survive an update', has_term( 'news', 'category', $p ) );
	T::ok( 'no longer sticky', ! is_sticky( $p->ID ) );
	$cm = get_comments( array( 'post_id' => $p->ID, 'orderby' => 'comment_ID', 'order' => 'ASC' ) );
	T::is( 'edited comment', array( count( $cm ), $cm[1]->comment_content ), array( 2, 'Second, edited' ) );
	T::is( 'mapped image is the only marked copy', (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = '_wpce_source' GROUP BY meta_value HAVING COUNT(*) > 1) d" ), 0 );
	$thumb = get_post_thumbnail_id( T::id( 'Pictures' ) );
	T::is( 'one old and one new copy', count( array_keys( $titles(), 'swapme', true ) ), (int) $args[1] );
	T::is( 'featured image size', wp_get_attachment_metadata( $thumb )['width'], (int) $args[2] );
	T::ok( 'and it has thumbnails', ! empty( wp_get_attachment_metadata( $thumb )['sizes'] ) );
}
T::is( 'nothing left half done', (int) $wpdb->get_var( "SELECT (SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key IN ('_wpce_pending','_wpce_settle')) + (SELECT COUNT(*) FROM $wpdb->termmeta WHERE meta_key IN ('_wpce_pending','_wpce_settle'))" ), 0 );
T::is( 'no job left behind', count( (array) glob( WPCompleteExport\Job::root() . '/*', GLOB_ONLYDIR ) ), 0 );
T::done();
