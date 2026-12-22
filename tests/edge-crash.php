<?php
/** wp --require: kill PHP the moment a replacement attachment is saved, once. */
WP_CLI::add_wp_hook( 'add_attachment', function ( $id ) {
	if ( 'swapme' === get_the_title( $id ) && ! is_file( '/tmp/wpce-killed' ) ) {
		touch( '/tmp/wpce-killed' );
		posix_kill( getmypid(), 9 );
	}
} );
