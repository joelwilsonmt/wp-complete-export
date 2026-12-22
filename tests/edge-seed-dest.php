<?php
/** wp eval-file, on edgedst: content of its own that an import must not damage. */
require __DIR__ . '/edge-lib.php';
$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->posts} SET post_date = '2020-01-01 00:00:00'" );
wp_cache_flush();
for ( $n = 0; $n < 60; $n++ ) {
	wp_insert_post( array( 'post_title' => "Filler $n", 'post_status' => 'publish' ) );
}
wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Local clash', 'post_name' => 'clash', 'post_status' => 'publish', 'post_date' => '2021-02-03 04:05:06' ) );
wp_insert_term( 'Local news', 'category', array( 'slug' => 'news', 'description' => 'Local text' ) );
wp_insert_user( array( 'user_login' => 'editor1', 'user_pass' => 'x', 'user_email' => 'e@example.com', 'role' => 'editor' ) );
wp_insert_user( array( 'user_login' => 'limited', 'user_pass' => 'limited', 'user_email' => 'l@example.com', 'role' => 'administrator' ) );
echo "padded\n";
