<?php
/** wp eval-file, on source with WooCommerce active. */
require __DIR__ . '/edge-lib.php';
$dir = wp_get_upload_dir()['basedir'] . '/woocommerce_uploads/2024/03';
wp_mkdir_p( $dir );
file_put_contents( "$dir/ebook.pdf", '%PDF-1.4 secret book' );
$file = wp_insert_attachment( array( 'post_title' => 'ebook', 'post_mime_type' => 'application/pdf' ), "$dir/ebook.pdf" );
update_option( 'woocommerce_downloads_require_login', 'yes' );
$img = T::id( 'gal1.jpg' );
$p   = new WC_Product_Simple();
$p->set_props( array( 'name' => 'Ebook', 'status' => 'publish', 'regular_price' => '9', 'downloadable' => true, 'virtual' => true, 'image_id' => $img, 'gallery_image_ids' => array( $img ) ) );
$p->set_downloads( array( array( 'name' => 'b', 'file' => wp_get_attachment_url( $file ), 'download_id' => 'x1' ) ) );
$p->save();
$c = new WC_Coupon();
$c->set_props( array( 'code' => 'TEN', 'product_ids' => array( $p->get_id() ) ) );
$c->save();
$o = wc_create_order();
$o->add_product( $p );
$o->set_billing_email( 'buyer@example.com' );
$o->save();
echo "seeded\n";
