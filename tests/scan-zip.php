<?php
/** php scan-zip.php <zip> <needle>... Fails if any entry contains a needle. */
$z = new ZipArchive();
if ( true !== $z->open( $argv[1] ) || ! $z->numFiles ) { echo "cannot open\n"; exit( 1 ); }
$bad = 0;
for ( $i = 0; $i < $z->numFiles; $i++ ) {
	foreach ( array_slice( $argv, 2 ) as $needle ) {
		if ( false !== stripos( $z->getFromIndex( $i ), $needle ) ) { ++$bad; echo "FAIL $needle found in " . $z->getNameIndex( $i ) . "\n"; }
	}
}
echo $bad ? '' : "OK, nothing private in $z->numFiles entries\n";
exit( $bad ? 1 : 0 );
