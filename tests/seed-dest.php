<?php
/** wp eval-file. Shifts IDs away from the source's and plants a same-named, different image. */
// Test sites install in the same second, which would make their default pages look like clones.
$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->posts} SET post_date = '2020-01-01 00:00:00'" );
wp_cache_flush();
for ( $n = 0; $n < 137; $n++ ) {
	wp_insert_post( array( 'post_title' => "Filler $n", 'post_status' => 'publish' ) );
	if ( $n % 4 === 0 ) { wp_insert_term( "Filler $n", 'category' ); }
}
$up = wp_upload_dir( '2024/03' );
$im = imagecreatetruecolor( 50, 50 );
imagejpeg( $im, $up['path'] . '/hero.jpg' );
wp_insert_attachment( array( 'post_title' => 'Local hero', 'post_mime_type' => 'image/jpeg' ), $up['path'] . '/hero.jpg' );
wp_insert_user( array( 'user_login' => 'robert', 'user_nicename' => 'bob', 'user_email' => 'robert@example.com', 'user_pass' => 'x', 'role' => 'author' ) );
wp_create_nav_menu( 'Main' );
if ( function_exists( 'pods_api' ) ) {
	// Pods definitions do not travel; Pods has its own migration tool for those.
	pods_api()->save_pod( array( 'name' => 'book', 'type' => 'post_type', 'object' => 'book', 'storage' => 'meta', 'create_extend' => 'extend', 'extend_pod_type' => 'post_type', 'extend_post_type' => 'book' ) );
	pods_api()->save_field( array( 'pod' => 'book', 'name' => 'podfile', 'label' => 'podfile', 'type' => 'file' ) );
}
echo "padded\n";
