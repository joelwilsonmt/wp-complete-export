<?php
/** wp eval-file, on dest after the second export was imported with --existing=update. */
$fail = 0;
$ok = function ( $n, $c, $i = null ) use ( &$fail ) { if ( ! $c ) { ++$fail; echo "FAIL $n " . wp_json_encode( $i ) . "\n"; } };
$a = get_page_by_path( 'book-c/book-a', OBJECT, 'book' );
$ok( 'title updated', 'Book A v2' === $a->post_title );
$ok( 'thumbnail changed', 'gal1.jpg' === get_the_title( get_post_thumbnail_id( $a ) ) );
$ok( 'removed meta is gone', ! metadata_exists( 'post', $a->ID, 'side_image_id' ) );
$ok( 'local meta kept', 'yes' === get_post_meta( $a->ID, 'local_only', true ) );
$ok( 'gallery shrank', 1 === count( get_post_meta( $a->ID, 'shots', true ) ) );
$ok( 'replaced file came over', 640 === ( wp_get_attachment_metadata( get_post_meta( $a->ID, 'pic_x', true ) )['width'] ?? 0 ) );
$ok( 'comments not doubled', 2 === count( get_comments( array( 'post_id' => $a->ID ) ) ) );
$ok( 'one of each', 4 === (int) array_sum( (array) wp_count_posts( 'book' ) ), wp_count_posts( 'book' ) );
$ok( 'a revision was kept as undo', in_array( 'Book "A" \\ é 漢', array_column( wp_get_post_revisions( $a->ID ), 'post_title' ), true ) );
echo $fail ? "$fail failed\n" : "OK, 9 checks\n";
exit( $fail ? 1 : 0 );
