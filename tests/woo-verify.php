<?php
/** wp eval-file, on dest with WooCommerce active. */
require __DIR__ . '/edge-lib.php';
$id = T::id( 'Ebook', 'product' );
$p  = wc_get_product( $id );
T::ok( 'product arrived', (bool) $p );
T::is( 'product image', get_the_title( $p->get_image_id() ), 'gal1.jpg' );
T::is( 'product gallery', array_map( 'intval', $p->get_gallery_image_ids() ), array( (int) $p->get_image_id() ) );
$file = array_values( $p->get_downloads() )[0]->get_file();
T::ok( 'download points at the protected folder here', 0 === strpos( $file, wp_get_upload_dir()['baseurl'] . '/woocommerce_uploads/' ), $file );
T::ok( 'and the file is there', is_file( str_replace( wp_get_upload_dir()['baseurl'], wp_get_upload_dir()['basedir'], $file ) ) );
$c = new WC_Coupon( 'TEN' );
T::is( 'coupon product', $c->get_product_ids(), array( $id ) );
T::done();
