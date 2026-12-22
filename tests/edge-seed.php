<?php
/** wp eval-file, on edgesrc. */
require __DIR__ . '/edge-lib.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
$up  = wp_upload_dir( '2024/05' );
$img = function ( $title, $args = array(), $noise = 0 ) use ( $up ) {
	$f = "$up[path]/$title.png";
	$w = $noise ? $noise : 400;
	$i = imagecreatetruecolor( $w, $w );
	if ( $noise ) { // Does not compress, so the zip needs several upload chunks.
		$raw = random_bytes( $w * $w * 3 );
		for ( $p = 0, $y = 0; $y < $w; $y++ ) { for ( $x = 0; $x < $w; $x++, $p += 3 ) { imagesetpixel( $i, $x, $y, ( ord( $raw[ $p ] ) << 16 ) | ( ord( $raw[ $p + 1 ] ) << 8 ) | ord( $raw[ $p + 2 ] ) ); } }
	} else {
		imagefill( $i, 0, 0, imagecolorallocate( $i, crc32( $title ) & 255, 99, 99 ) );
	}
	imagepng( $i, $f );
	$id = wp_insert_attachment( wp_slash( $args + array( 'post_title' => $title, 'post_mime_type' => 'image/png' ) ), $f );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $f ) );
	return $id;
};
$mk = fn( $type, $title, $args = array() ) => wp_insert_post( wp_slash( $args + array( 'post_type' => $type, 'post_title' => $title, 'post_status' => 'publish' ) ) );
$home = home_url();

$incap = $img( 'incaption' );
$photo = $img( 'photo', array( 'post_excerpt' => 'By <a href="' . wp_get_attachment_url( $incap ) . '">x</a>' ) );
$swap  = $img( 'swapme' );
$solo  = $img( 'onlyvault' );
$gone  = $img( 'gone' );

$cat  = wp_insert_term( 'News', 'category', array( 'description' => 'From source' ) )['term_id'];
$tag  = wp_insert_term( 'Red', 'post_tag' )['term_id'];
$mood = wp_insert_term( 'Calm', 'mood', array( 'description' => 'x' ) )['term_id'];
$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->term_taxonomy, array( 'description' => "<h2>Big</h2><a href=\"$home/kid/\">k</a>" ), array( 'term_id' => $mood ) );
$sub  = wp_insert_term( 'Very calm', 'mood', array( 'parent' => $mood ) )['term_id'];
$only = wp_insert_term( 'Teal', 'shade' )['term_id'];
$sg   = wp_insert_term( 'SG term', 'secretgenre' )['term_id'];

$entry = $mk( 'form_entry', 'SecretEntry' );
$mk( 'shop_subscription', 'SecretSubscription' );
update_option( 'wpce_meta_keys', 'shade_ref = term' );

// Pages: nested, and with slugs that exist at the top level on the receiving site.
$docs = $mk( 'page', 'Docs' );
$kid  = $mk( 'page', 'Clash', array( 'post_parent' => $docs, 'post_name' => 'clash' ) );
$mk( 'page', 'Alpha', array( 'post_name' => 'alpha' ) );
$mk( 'page', 'Beta', array( 'post_name' => 'beta', 'post_content' => '<!-- wp:html --><iframe src="https://e.test"></iframe><!-- /wp:html -->' ) );
$pics = $mk( 'page', 'Pictures', array( 'post_content' => "<img class=\"wp-image-$photo\" src=\"" . wp_get_attachment_url( $photo ) . '">' ) );
set_post_thumbnail( $pics, $swap );
update_post_meta( $pics, 'shade_ref', $only );
update_post_meta( $pics, 'gone_image', $gone );
update_post_meta( $pics, 'logo_image', 777777 );  // Looks like an image ID, but is not one.
update_post_meta( $pics, 'template_id', 888888 ); // The same for a post.
unlink( get_attached_file( $gone ) );
foreach ( (array) glob( "$up[path]/gone-*" ) as $f ) { unlink( $f ); }

// Posts.
$post = $mk( 'post', 'Sticky one', array( 'post_name' => 'sticky-one', 'post_content' => "<a href=\"$home/?p=$entry\">lost</a> <a href=\"/?p=$entry\">rel</a> <a href=\"/?page_id=$docs\">docs</a> <a href=\"$home/?cat=$cat\">news</a>" ) );
wp_set_object_terms( $post, array( $cat ), 'category' );
wp_set_object_terms( $post, array( $tag ), 'post_tag' );
wp_set_object_terms( $post, array( $sub, $mood ), 'mood' );
stick_post( $post );
$c = fn( $text, $args = array() ) => wp_insert_comment( wp_slash( $args + array( 'comment_post_ID' => $post, 'comment_content' => $text, 'comment_author' => 'Ann', 'comment_author_email' => 'ann@example.com', 'comment_approved' => 1 ) ) );
$c( 'Nice <script>alert(1)</script>post', array( 'comment_author_url' => 'javascript:alert(1)' ) );
$c( 'Second' );
$c( 'SecretNote', array( 'comment_type' => 'note' ) );

$coupon = $mk( 'shop_coupon', 'SAVE10' );
update_post_meta( $coupon, 'product_ids', "$docs,$kid" );
update_post_meta( $coupon, 'product_categories', array( $cat ) );
update_post_meta( $coupon, 'customer_email', array( 'vip@example.com' ) );
add_post_meta( $coupon, '_used_by', 'vip@example.com' );
update_post_meta( $coupon, 'usage_count', 7 );

$v = $mk( 'vault', 'Vault doc' );
set_post_thumbnail( $v, $solo );
wp_set_object_terms( $v, array( $sg ), 'secretgenre' );

// Media of an unpublished post must not slip into a "published only" export.
$draft = $mk( 'post', 'SecretDraft', array( 'post_status' => 'draft' ) );
wp_update_post( array( 'ID' => $img( 'SecretPicture' ), 'post_parent' => $draft ) );
$img( 'unused' );

$p = $mk( 'promo', 'Promo', array( 'post_content' => '<p>ok</p><iframe src="https://e.test"></iframe>' ) );
update_post_meta( $p, 'embed_html', '<b>b</b><iframe src="https://e.test"></iframe>' );
foreach ( array( 'noise1', 'noise2', 'noise3' ) as $x ) {
	add_post_meta( $p, "{$x}_image", $img( $x, array(), 700 ) );
}
echo "seeded\n";
