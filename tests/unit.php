<?php
/** Unit tests for the Rewriter and ZipWriter. No WordPress needed: php tests/unit.php */
namespace WPCompleteExport;

define( 'ABSPATH', __DIR__ );
foreach ( array( 'RefMapper', 'Context', 'Rewriter' ) as $c ) {
	require_once __DIR__ . "/../plugin/wp-complete-export/src/$c.php";
}

/** Attachments/posts/terms below 1000 map to id+1 (so double mapping is caught); 900+ is unresolved. */
final class FakeMapper implements RefMapper {
	public function id( string $type, int $id, bool $soft ): ?int {
		if ( $id >= 900 ) {
			return $soft ? null : 0;
		}
		return $id + array( 'attachment' => 1, 'post' => 100, 'term' => 200, 'user' => 300 )[ $type ];
	}
	public function upload( string $rel ): ?string {
		return false !== strpos( $rel, 'missing' ) ? null : 'https://new.test/files/' . $rel;
	}
	public function link( string $rest, bool $relative = false ): ?string {
		return 'https://new.test' . $rest;
	}
}

$ctx = new Context(
	array(
		'acf'   => array( 'field_img' => 'image', 'field_gal' => 'gallery', 'field_rel' => 'relationship', 'field_num' => 'number', 'field_tax' => 'taxonomy', 'field_rep' => 'repeater', 'field_user' => 'user', 'field_icon' => 'icon_picker' ),
		'rules' => array( 'post' => array( '_thumbnail_id' => 'attachment', 'my_*_pic' => 'attachment', 'photo_count' => 'ignore', 'grp' => array( 'fields' => array( 'cover' => 'attachment', 'who' => 'post' ) ) ) ),
	)
);
$rw = new Rewriter( array( 'homes' => array( 'https://old.test' ), 'uploads' => array( 'https://old.test/wp-content/uploads' ) ), $ctx, new FakeMapper() );

$fail = 0;
$n    = 0;
function check( string $name, $got, $want ): void {
	global $fail, $n;
	++$n;
	if ( json_encode( $got ) !== json_encode( $want ) ) {
		++$fail;
		echo "FAIL $name\n  want " . json_encode( $want, 192 ) . "\n  got  " . json_encode( $got, 192 ) . "\n";
	}
}
$meta = static function ( array $assoc ) use ( $rw ) {
	$pairs = array();
	foreach ( $assoc as $k => $v ) {
		$pairs[] = array( $k, $v );
	}
	return array_column( $rw->meta( 'post', $pairs ), 1, 0 );
};
$up = 'https://old.test/wp-content/uploads/';
$nu = 'https://new.test/files/';

// Meta.
check( 'thumbnail', $meta( array( '_thumbnail_id' => '5' ) ), array( '_thumbnail_id' => '6' ) );
check( 'thumbnail unresolved is cleared', $meta( array( '_thumbnail_id' => '950' ) ), array( '_thumbnail_id' => '' ) );
check( 'wildcard rule', $meta( array( 'my_big_pic' => '5,6' ) ), array( 'my_big_pic' => '6,7' ) );
check( 'ignore rule', $meta( array( 'photo_count' => '5' ) ), array( 'photo_count' => '5' ) );
check( 'acf image', $meta( array( 'x' => '5', '_x' => 'field_img' ) ), array( 'x' => '6', '_x' => 'field_img' ) );
check( 'acf repeater child', $meta( array( 'rows' => '2', '_rows' => 'field_rep', 'rows_0_x' => '5', '_rows_0_x' => 'field_img' ) ), array( 'rows' => '2', '_rows' => 'field_rep', 'rows_0_x' => '6', '_rows_0_x' => 'field_img' ) );
check( 'acf gallery drops unresolved', $meta( array( 'g' => array( '5', '950', '6' ), '_g' => 'field_gal' ) )['g'], array( '6', '7' ) );
check( 'acf number named photo untouched', $meta( array( 'photo' => '5', '_photo' => 'field_num' ) )['photo'], '5' );
check( 'acf relationship', $meta( array( 'r' => array( '5' ), '_r' => 'field_rel' ) )['r'], array( '105' ) );
check( 'acf taxonomy single', $meta( array( 't' => 5, '_t' => 'field_tax' ) )['t'], 205 );
check( 'acf user', $meta( array( 't' => '5', '_t' => 'field_user' ) )['t'], '305' );
check( 'acf icon picker', $meta( array( 'i' => array( 'type' => 'media_library', 'value' => '5' ), '_i' => 'field_icon' ) )['i'], array( 'type' => 'media_library', 'value' => '6' ) );
check( 'guessed key', $meta( array( 'hero_image_id' => '5', 'heroImage' => '5', 'price' => '5', 'show_image' => '5', 'image' => '1' ) ), array( 'hero_image_id' => '6', 'heroImage' => '6', 'price' => '5', 'show_image' => '5', 'image' => '1' ) );
check( 'group rule', $meta( array( 'grp' => array( array( 'cover' => '5', 'who' => 5, 'n' => 5 ) ) ) )['grp'], array( array( 'cover' => '6', 'who' => 105, 'n' => 5 ) ) );
check( 'carbon', $meta( array( '_crb_photo' => '5', '_s|photo|0|0|value' => '5', '_s|n|0|0|value' => '5', '_a|||0|value' => 'post:page:5', '_a|||0|type' => 'post', '_a|||0|id' => '5' ) ), array( '_crb_photo' => '6', '_s|photo|0|0|value' => '6', '_s|n|0|0|value' => '5', '_a|||0|value' => 'post:page:105', '_a|||0|type' => 'post', '_a|||0|id' => '105' ) );
check( 'menu item', $meta( array( '_menu_item_type' => 'taxonomy', '_menu_item_object_id' => '5' ) )['_menu_item_object_id'], '205' );

// Builders.
$el = '[{"id":"1234567","settings":{"image":{"url":"https:\/\/old.test\/wp-content\/uploads\/a.jpg","id":5},"wp_gallery":[{"id":6,"url":"https:\/\/old.test\/wp-content\/uploads\/b.jpg"}],"x":{},"y":[],"template_id":"5","editor":"<p class=\"q\">caf\u00e9<\/p>"}}]';
check( 'elementor', $rw->value( $el, '_elementor_data' ), str_replace( array( 'old.test\/wp-content\/uploads', '"id":6', '"id":5', '"template_id":"5"' ), array( 'new.test\/files', '"id":7', '"id":6', '"template_id":"105"' ), $el ) );
$bb = (object) array( 'photo' => 5, 'photo_src' => $up . 'a.jpg', 'photos' => array( 5, 6 ), 'width' => 5, 'e' => new \stdClass() );
check( 'beaver builder', $rw->value( array( 'n1' => (object) array( 'settings' => $bb ) ) ), array( 'n1' => array( 'settings' => array( 'photo' => 6, 'photo_src' => $nu . 'a.jpg', 'photos' => array( 6, 7 ), 'width' => 5, 'e' => new \stdClass() ) ) ) );
check( 'wpbakery', $rw->content( '[vc_single_image image="5" img_size="5"][vc_gallery images="5,6"][vc_row css=".x{background:url(' . $up . 'a.jpg?id=5) !important;}"]' ), '[vc_single_image image="6" img_size="5"][vc_gallery images="6,7"][vc_row css=".x{background:url(' . $nu . 'a.jpg?id=6) !important;}"]' );
check( 'wpbakery link', $rw->content( '[vc_btn link="url:https%3A%2F%2Fold.test%2Fabout%2F|title:x"]' ), '[vc_btn link="url:https%3A%2F%2Fnew.test%2Fabout%2F|title:x"]' );
check( 'divi', $rw->content( '[et_pb_image src="' . $up . 'a.jpg" /][et_pb_gallery gallery_ids="5,6"]' ), '[et_pb_image src="' . $nu . 'a.jpg" /][et_pb_gallery gallery_ids="6,7"]' );

// Classic content.
check( 'classic', $rw->content( '[caption id="attachment_5" align="x"]<img class="a wp-image-5" src="' . $up . 'a-300x200.jpg" srcset="' . $up . 'a.jpg 900w, ' . $up . 'a-300x200.jpg 300w">[/caption]' ), '[caption id="attachment_6" align="x"]<img class="a wp-image-6" src="' . $nu . 'a-300x200.jpg" srcset="' . $nu . 'a.jpg 900w, ' . $nu . 'a-300x200.jpg 300w">[/caption]' );
check( 'gallery shortcode', $rw->content( '[gallery ids="5,950,6" columns="5"]' ), '[gallery ids="6,7" columns="5"]' );
check( 'filename that looks like an id', $rw->content( '<img src="' . $up . 'attachment_5.jpg">' ), '<img src="' . $nu . 'attachment_5.jpg">' );
check( 'sentence end', $rw->content( 'See ' . $up . 'a.jpg. Or https://old.test.' ), 'See ' . $nu . 'a.jpg. Or https://new.test.' );
check( 'other hosts untouched', $rw->content( 'https://old.test.evil.com/x https://sub.old.test/ https://old.test:8080/' ), 'https://old.test.evil.com/x https://sub.old.test/ https://old.test:8080/' );
check( 'missing upload untouched', $rw->content( $up . 'missing.jpg' ), $up . 'missing.jpg' );
check( 'relative url', $rw->content( '<img src="/wp-content/uploads/a.jpg">' ), '<img src="/files/a.jpg">' );
check( 'escaped json in html', $rw->content( '<div data-x="{&quot;u&quot;:&quot;https:\/\/old.test\/wp-content\/uploads\/a.jpg&quot;}">' ), '<div data-x="{&quot;u&quot;:&quot;https:\/\/new.test\/files\/a.jpg&quot;}">' );

// Blocks.
check( 'image block', $rw->content( "<!-- wp:image {\"id\":5,\"style\":{}} -->\n<figure><img src=\"{$up}a.jpg\" class=\"wp-image-5\"/></figure>\n<!-- /wp:image -->" ), "<!-- wp:image {\"id\":6,\"style\":{}} -->\n<figure><img src=\"{$nu}a.jpg\" class=\"wp-image-6\"/></figure>\n<!-- /wp:image -->" );
check( 'unchanged block is byte-identical', $rw->content( '<!-- wp:foo/bar { "a" : 1.0, "b":"\u003c" } /-->' ), '<!-- wp:foo/bar { "a" : 1.0, "b":"\u003c" } /-->' );
check( 'synced pattern', $rw->content( '<!-- wp:block {"ref":5} /-->' ), '<!-- wp:block {"ref":105} /-->' );
check( 'query block', $rw->content( '<!-- wp:query {"queryId":5,"query":{"perPage":5,"taxQuery":{"category":[5]}}} -->' ), '<!-- wp:query {"queryId":5,"query":{"perPage":5,"taxQuery":{"category":[205]}}} -->' );
check( 'nav link', $rw->content( '<!-- wp:navigation-link {"id":5,"kind":"taxonomy","url":"https://old.test/c/"} /-->' ), '<!-- wp:navigation-link {"id":205,"kind":"taxonomy","url":"https://new.test/c/"} /-->' );
check( 'acf block', $rw->content( '<!-- wp:acf/hero {"name":"acf/hero","data":{"pic":5,"_pic":"field_img","n":5,"_n":"field_num"}} /-->' ), '<!-- wp:acf/hero {"name":"acf/hero","data":{"pic":6,"_pic":"field_img","n":5,"_n":"field_num"}} /-->' );
check( 'third-party block', $rw->content( '<!-- wp:kadence/x {"bgImgID":5,"uniqueID":5} /-->' ), '<!-- wp:kadence/x {"bgImgID":6,"uniqueID":5} /-->' );
$b = $rw->content( '<!-- wp:x/y {"mediaId":5,"t":"a\u002d\u002db \u003cb\u003e \u0022q\u0022 c:\\\\"} /-->' );
preg_match( '/{.*}/', $b, $m );
check( 'block escaping round-trips', json_decode( $m[0], true ), array( 'mediaId' => 6, 't' => 'a--b <b> "q" c:\\' ) );
check( 'block escaping comment-safe', substr_count( $b, '--' ), 2 );

if ( is_file( __DIR__ . '/unit-zip.php' ) ) {
	require __DIR__ . '/unit-zip.php';
}
require __DIR__ . '/unit-more.php';
echo $fail ? "$fail of $n failed\n" : "OK, $n checks\n";
exit( $fail ? 1 : 0 );
