<?php
/** ZipWriter: resuming after a crash, and zip64 (forced on with a low limit). Included by unit.php. */
namespace WPCompleteExport;

require_once __DIR__ . '/../plugin/wp-complete-export/src/ZipWriter.php';

foreach ( array( 'zip32' => 0xFFFFFFFF, 'zip64' => 100 ) as $label => $limit ) {
	$path = sys_get_temp_dir() . '/wpce-' . getmypid() . ".$label.zip";
	$bin  = random_bytes( 5000 );
	file_put_contents( "$path.src", $bin );
	$z = new ZipWriter( $path, array(), $limit );
	$z->add_string( 'a.json', str_repeat( '{"a":1}', 100 ) );
	$state = $z->state();
	$z->add_file( 'lost', "$path.src" ); // Written but never saved, as in a crash.
	unset( $z );
	$z = new ZipWriter( $path, $state, $limit );
	$z->add_file( 'media/1', "$path.src" );
	$z->add_string( 'data/é.json', '' );
	$z->finish();
	$z->close();
	$r = new \ZipArchive();
	check( "$label opens", $r->open( $path, \ZipArchive::CHECKCONS ), true );
	check( "$label entries", array( $r->numFiles, $r->locateName( 'lost' ) ), array( 3, false ) );
	check( "$label content", array( $r->getFromName( 'a.json' ) === str_repeat( '{"a":1}', 100 ), $r->getFromName( 'media/1' ) === $bin, $r->getFromName( 'data/é.json' ) ), array( true, true, '' ) );
	exec( 'python3 -c "import sys,zipfile; sys.exit(zipfile.ZipFile(sys.argv[1]).testzip() is not None)" ' . escapeshellarg( $path ), $o, $code );
	check( "$label python reads it", $code, 0 );
	unlink( $path );
	unlink( "$path.src" );
}
