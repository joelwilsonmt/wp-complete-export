<?php
/** Regression tests for bugs found in review, plus the classes that barely need WordPress. Included by unit.php. */
namespace WPCompleteExport;

/** Just enough WordPress for the classes under test. */
foreach ( array(
	'apply_filters' => 'function apply_filters( $n, $v ) { return $v; }',
	'is_serialized' => 'function is_serialized( $s ) { return is_string( $s ) && ( "N;" === $s || (bool) preg_match( "/^[aOsbidC]:/", $s ) ); }',
	'wp_slash'      => 'function wp_slash( $v ) { return is_array( $v ) ? array_map( "wp_slash", $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }',
	'get_option'    => 'function get_option( $n, $d = false ) { return $GLOBALS["options"][ $n ] ?? $d; }',
	'wp_kses_post'  => 'function wp_kses_post( $s ) { return preg_replace( "~</?(script|iframe)[^>]*>~", "", $s ); }',
	'sanitize_key'  => 'function sanitize_key( $s ) { return preg_replace( "/[^a-z0-9_\-]/", "", strtolower( $s ) ); }',
	'sanitize_text_field' => 'function sanitize_text_field( $s ) { return trim( strip_tags( $s ) ); }',
	'untrailingslashit' => 'function untrailingslashit( $s ) { return rtrim( $s, "/\\\\" ); }',
	'map_deep'      => 'function map_deep( $v, $f ) { if ( is_object( $v ) ) { foreach ( get_object_vars( $v ) as $k => $x ) { $v->$k = map_deep( $x, $f ); } return $v; } return is_array( $v ) ? array_map( fn( $x ) => map_deep( $x, $f ), $v ) : $f( $v ); }',
	'esc_url_raw'   => 'function esc_url_raw( $s ) { return 0 === strpos( $s, "http" ) ? $s : ""; }',
) as $name => $code ) {
	if ( ! function_exists( "\\$name" ) ) {
		eval( $code ); // phpcs:ignore -- Defined globally below.
	}
}
foreach ( array( 'Util', 'Package', 'FieldRules', 'Types' ) as $c ) {
	require_once __DIR__ . "/../plugin/wp-complete-export/src/$c.php";
}
$call = static function ( string $class, string $method, ...$args ) {
	$m = new \ReflectionMethod( __NAMESPACE__ . "\\$class", $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invoke( null, ...$args );
};
$throws = static function ( callable $f ): string {
	try {
		$f();
		return '';
	} catch ( \Throwable $e ) {
		return $e->getMessage();
	}
};

/* Rewriter: ID lists in every spelling. */
check( 'list with trailing comma', $meta( array( 'my_a_pic' => '5,6,' ) )['my_a_pic'], '6,7' );
check( 'list with spaces', $meta( array( 'my_a_pic' => '5 6' ) )['my_a_pic'], '6,7' );
check( 'JSON list, typed', $meta( array( 'my_a_pic' => '["5",950,6]' ) )['my_a_pic'], '["6",7]' );
check( 'JSON list, guessed', $meta( array( 'gallery_image_ids' => '[5,6]' ) )['gallery_image_ids'], '[6,7]' );
check( 'unquoted shortcode attributes', $rw->content( '[gallery ids=5,6 columns=5][product id=5]' ), '[gallery ids=6,7 columns=5][product id=105]' );
check( 'shortcode whose only image is missing', $rw->content( '[gallery ids=950]' ), '[gallery ids=""]' );
check( 'woocommerce shortcodes', $rw->content( '[products ids="5, 6" limit="5"][product_page id="5"][add_to_cart id="5"][product_categories ids="5"]' ), '[products ids="105,106" limit="5"][product_page id="105"][add_to_cart id="105"][product_categories ids="205"]' );
check( 'wpbakery grids', $rw->content( '[vc_media_grid include="5,6"][vc_basic_grid include="5" taxonomies="6" max_items="5"]' ), '[vc_media_grid include="6,7"][vc_basic_grid include="105" taxonomies="206" max_items="5"]' );
$group = static fn( $id, $url ) => rawurlencode( '[{"image":"' . $id . '","link":"' . $url . '"}]' );
check( 'wpbakery param group', $rw->content( '[vc_x values="' . $group( 5, $up . 'a.jpg' ) . '"]' ), '[vc_x values="' . $group( 6, $nu . 'a.jpg' ) . '"]' );
check( 'untouched param group is byte-identical', $rw->content( '[vc_x values="%5B%7B%22a%22%3A%22b%22%7D%5D"]' ), '[vc_x values="%5B%7B%22a%22%3A%22b%22%7D%5D"]' );

/* Rewriter: blocks and links. */
check( 'latest posts, old scalar category', $rw->content( '<!-- wp:latest-posts {"categories":"5"} /-->' ), '<!-- wp:latest-posts {"categories":"205"} /-->' );
check( 'latest posts, category objects', $rw->content( '<!-- wp:latest-posts {"categories":[{"id":5,"name":"x"}]} /-->' ), '<!-- wp:latest-posts {"categories":[{"id":205,"name":"x"}]} /-->' );
check( 'query block, old term lists', $rw->content( '<!-- wp:query {"query":{"categoryIds":[5],"tagIds":[6]}} -->' ), '<!-- wp:query {"query":{"categoryIds":[205],"tagIds":[206]}} -->' );
check( 'avatar block', $rw->content( '<!-- wp:avatar {"userId":5} /-->' ), '<!-- wp:avatar {"userId":305} /-->' );
check( 'image with class and data-id is mapped once each', $rw->content( '<img data-id="5" class="wp-image-5" src="' . $up . 'a.jpg">' ), '<img data-id="6" class="wp-image-6" src="' . $nu . 'a.jpg">' );
check( 'relative link with an ID', $rw->content( '<a href="/?p=5">x</a><a href="/about/">y</a><a href="//cdn.test/?p=5">z</a>' ), '<a href="https://new.test/?p=5">x</a><a href="/about/">y</a><a href="//cdn.test/?p=5">z</a>' );
$sub = new Rewriter( array( 'homes' => array( 'https://old.test/blog' ), 'uploads' => array() ), $ctx, new FakeMapper() );
check( 'relative link on a subfolder site', $sub->content( '<a href="/blog/?p=5">x</a>' ), '<a href="https://new.test/?p=5">x</a>' );

/* Context: rules for one post type. */
$typed = new Context( array( 'acf' => array(), 'rules' => array( 'post' => array( 'a' => 'post' ), 'post:shop_coupon' => array( 'product_ids' => 'post' ) ) ) );
check( 'rule for a type', array( $typed->rule( 'post:shop_coupon', 'product_ids' ), $typed->rule( 'post:shop_coupon', 'a' ), $typed->rule( 'post:page', 'product_ids' ), $typed->rule( 'term', 'a' ) ), array( 'post', 'post', null, null ) );

/* Util. */
check( 'decode serialized', Util::decode( serialize( array( 'a' => 1 ) ), $ok ), array( 'a' => 1 ) );
check( 'decode ok flag', $ok, true );
Util::decode( 'a:1:{broken', $ok );
check( 'decode broken data', $ok, false );
Util::decode( 'O:8:"DateTime":0:{}', $ok );
check( 'decode refuses PHP objects', $ok, false );
check( 'decode allows stdClass', Util::decode( serialize( (object) array( 'a' => 1 ) ), $ok ), (object) array( 'a' => 1 ) );
$bytes = "caf\xe9 \x00 é";
check( 'json keeps invalid UTF-8', Util::unjson( Util::json( array( 'x' => $bytes ) ) )['x'] === $bytes, true );
check( 'slash reaches into objects', stripslashes( Util::slash( (object) array( 'a' => 'b\\c' ) )->a ), 'b\\c' );
check( 'reserved meta in any case', array_map( array( Util::class, 'is_skipped_meta' ), array( '_WP_Attached_File', '_wpce_source', '_WPCE_x', '_edit_lock', 'title' ) ), array( true, true, true, true, false ) );
check( 'kses in nested meta', Util::kses( array( 'a' => '<b>x</b><script>', 'n' => 5, 'j' => '{"h":"\u003ciframe\u003ey"}' ) ), array( 'a' => '<b>x</b>', 'n' => 5, 'j' => '{"h":"y"}' ) );

/* FieldRules: the settings box. */
check( 'settings lines', FieldRules::parse( "a = image\n\n b=Post \nnonsense\nc = banana" ), array( array( 'a' => 'attachment', 'b' => 'post', 'nonsense' => 'attachment' ), array( 'c = banana' ) ) );

/* Types: definitions from a file are not trusted. */
$clean = $call( 'Types', 'clean', 'post_types', 'book', array(
	'label'                 => '<script>x</script>Books',
	'public'                => '1',
	'show_in_menu'          => 'edit.php?post_type=x',
	'rewrite'               => array( 'slug' => 'books', 'with_front' => 0, 'evil' => 1 ),
	'register_meta_box_cb'  => 'phpinfo',
	'rest_controller_class' => 'Evil',
	'menu_position'         => array( 1 ),
	'supports'              => array( 'title', 'editor' ),
	'menu_icon'             => 'dashicons-book',
) );
check( 'definition cleaned', $clean, array( 'label' => 'xBooks', 'public' => true, 'show_in_menu' => true, 'rewrite' => array( 'slug' => 'books', 'with_front' => false ), 'menu_icon' => 'dashicons-book', 'supports' => array( 'title', 'editor' ) ) );
check( 'bad type name', (bool) $throws( fn() => $call( 'Types', 'clean', 'post_types', 'Bad Name', array() ) ), true );
check( 'acf checks', array( Types::acf_problem( 'acf-field-group', array( 'key' => 'g', 'fields' => array(), 'location' => array() ) ), '' !== Types::acf_problem( 'acf-field-group', array( 'key' => 'g', 'fields' => 'x' ) ), '' !== Types::acf_problem( 'acf-post-type', array() ) ), array( '', true, true ) );

/* Package. */
$zip = static function ( array $entries ): string {
	$file = tempnam( sys_get_temp_dir(), 'wpce' );
	$z    = new \ZipArchive();
	$z->open( $file, \ZipArchive::OVERWRITE );
	foreach ( $entries as $name => $data ) {
		$z->addFromString( $name, $data );
	}
	$z->close();
	return $file;
};
$manifest = array( 'generator' => 'wp-complete-export', 'format' => Package::FORMAT, 'key' => Package::key( 'https://a.test' ), 'source' => array( 'homes' => array( 'https://a.test' ), 'uploads' => array() ) );
$good     = $zip( array( 'manifest.json' => Util::json( $manifest ), 'media/1' => 'abc' ) );
$p        = new Package( $good );
check( 'package opens', $p->manifest()['key'], $manifest['key'] );
check( 'package has', array( $p->has( 'media/1' ), $p->has( 'media/2' ) ), array( true, false ) );
$p->copy( 'media/1', "$good.out" );
check( 'package copy', file_get_contents( "$good.out" ), 'abc' );
check( 'key ignores the scheme', Package::key( 'http://a.test' ), $manifest['key'] );
foreach ( array(
	'not a zip'           => __FILE__,
	'no manifest'         => $zip( array( 'x' => 'y' ) ),
	'other format'        => $zip( array( 'manifest.json' => Util::json( array( 'format' => 1 ) + $manifest ) ) ),
	'key of another site' => $zip( array( 'manifest.json' => Util::json( array( 'key' => Package::key( 'https://b.test' ) ) + $manifest ) ) ),
) as $why => $file ) {
	check( "package refused: $why", '' !== $throws( fn() => ( new Package( $file ) )->manifest() ), true );
	if ( __FILE__ !== $file ) {
		unlink( $file );
	}
}
unlink( $good );
unlink( "$good.out" );

/* ZipWriter failures. */
$path = sys_get_temp_dir() . '/wpce-' . getmypid() . '.fail.zip';
$z    = new ZipWriter( $path );
$z->add_string( 'a', 'b' );
$state = $z->state();
$type  = '';
try {
	$z->add_file( 'x', '/nonexistent' );
} catch ( \Throwable $e ) {
	$type = get_class( $e );
}
check( 'an unreadable file is the file\'s fault', $type, 'InvalidArgumentException' );
check( 'and leaves the zip alone', $z->state(), $state );
unset( $z );
file_put_contents( $path, 'x' );
check( 'a truncated export is noticed', (bool) $throws( fn() => new ZipWriter( $path, $state ) ), true );
unlink( $path );
unlink( "$path.dir" );
