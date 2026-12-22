<?php
/**
 * wp eval-file, one short import step per process, as the browser does it. PHP is killed
 * mid-item at chosen points. Exit codes: 0 done, 3 more to do, 9 killed.
 */
use WPCompleteExport\{Job, Importer, Package};
$file = $args[0];
$note = '/tmp/wpce-step.json';
$s    = is_file( $note ) ? json_decode( file_get_contents( $note ), true ) : array( 'kills' => array() );
$kill = function ( $what, $max ) use ( &$s, $note ) {
	$s['kills'][ $what ] = $s['kills'][ $what ] ?? 0;
	if ( $s['kills'][ $what ] < $max ) {
		++$s['kills'][ $what ];
		file_put_contents( $note, json_encode( $s ) );
		posix_kill( getmypid(), 9 );
	}
};
if ( empty( $s['job'] ) ) {
	$job = Job::create( 'import', array( 'path' => $file ) );
	Importer::begin( $job, array( 'existing' => 'skip', 'status' => 'keep', 'author' => 1, 'post_types' => array_keys( ( new Package( $file ) )->manifest()['types'] ), 'links' => true, 'comments' => true, 'register' => true, 'acf' => true ) );
	$s['job'] = $job->id;
	file_put_contents( $note, json_encode( $s ) );
}
add_filter( 'wp_generate_attachment_metadata', function ( $m, $id ) use ( $kill ) { if ( 'gal2.jpg' === get_the_title( $id ) ) { $kill( 'gal2', 1 ); } return $m; }, 10, 2 );
add_filter( 'wpce_import_post', function ( $p ) use ( $kill ) { if ( 'Book C' === $p['title'] ) { $kill( 'c', 2 ); } if ( 'Sample Page' === $p['title'] ) { $kill( 'sample', 99 ); } return $p; } );
$job = Job::load( $s['job'] );
$job->lock();
if ( ( new Importer( $job ) )->run( 2 ) ) {
	echo implode( "\n", $job->log_lines( 500 ) ), "\n", json_encode( $job->state['counts'] ), "\nkills ", json_encode( $s['kills'] ), "\n";
	unlink( $note );
	exit( 0 );
}
exit( 3 );
