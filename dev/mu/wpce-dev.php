<?php
/** Dev sites only. The CPT, taxonomy and Meta Box fields exist on the source and not on the destination. */
add_filter( 'doing_it_wrong_trigger_error', '__return_false' );
if ( 'edgesrc' === DB_NAME ) {
	add_action( 'init', function () {
		$type = fn( $name, $args ) => register_post_type( $name, $args + array( 'label' => ucfirst( $name ), 'public' => true, 'supports' => array( 'title', 'editor', 'comments' ) ) );
		$type( 'vault', array( 'capability_type' => 'vault', 'map_meta_cap' => true, 'show_in_rest' => true ) );
		$type( 'promo', array() );
		$type( 'shop_coupon', array( 'public' => false ) );
		$type( 'shop_subscription', array( 'public' => false ) );
		$type( 'form_entry', array( 'public' => false ) );
		register_taxonomy( 'mood', array( 'post', 'page' ), array( 'label' => 'Moods', 'public' => true, 'hierarchical' => true ) );
		register_taxonomy( 'shade', 'promo', array( 'label' => 'Shades', 'public' => true ) ); // Pages reach it through a field only.
		register_taxonomy( 'secretgenre', 'vault', array( 'label' => 'SG', 'public' => true ) );
	} );
} elseif ( 'edgedst' === DB_NAME ) {
	// "limited" is an administrator who may not post any HTML, as on multisite.
	add_filter( 'map_meta_cap', fn( $caps, $cap, $user ) => 'unfiltered_html' === $cap && 'limited' === ( get_userdata( $user )->user_login ?? '' ) ? array( 'do_not_allow' ) : $caps, 10, 3 );
	add_filter( 'automatic_updater_disabled', '__return_true' );
} elseif ( 'source' === DB_NAME ) {
	add_action( 'init', function () {
		register_taxonomy( 'genre', 'book', array( 'label' => 'Genres', 'public' => true, 'hierarchical' => true, 'show_in_rest' => true ) );
		register_post_type( 'book', array( 'label' => 'Books', 'public' => true, 'has_archive' => true, 'hierarchical' => true, 'show_in_rest' => true, 'menu_icon' => 'dashicons-book', 'supports' => array( 'title', 'editor', 'thumbnail', 'comments', 'custom-fields', 'revisions', 'page-attributes' ) ) );
	} );
	add_filter( 'rwmb_meta_boxes', function ( $boxes ) {
		$boxes[] = array( 'title' => 'MB', 'post_types' => 'book', 'fields' => array( array( 'id' => 'mb_pictures_x', 'type' => 'image_advanced' ), array( 'id' => 'mb_linked', 'type' => 'post', 'post_type' => 'page' ) ) );
		return $boxes;
	} );
} else {
	// On dest, Pods registers "book" itself, without revisions. The bare site covers our own registration.
	add_action( 'init', function () { add_post_type_support( 'book', 'revisions' ); }, 100 );
	// Lets the destination container fetch http://localhost:18081 for "link to them" exports.
	add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'http://localhost:18081/' ) ) {
			return $pre;
		}
		$args['reject_unsafe_urls'] = false;
		$args['headers']['Host']    = 'localhost:18081';
		return wp_remote_get( str_replace( 'http://localhost:18081/', 'http://source/', $url ), $args );
	}, 10, 3 );
}
