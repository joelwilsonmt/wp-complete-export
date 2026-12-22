<?php
/** Drives the admin endpoints as a browser would. Needs edgesrc (18084) and edgedst (18085) running and seeded. */
$fail = 0;
$n    = 0;
function check( $name, $got, $want = true ) {
	global $fail, $n;
	++$n;
	if ( $got !== $want ) {
		++$fail;
		echo "FAIL $name\n  want " . json_encode( $want ) . "\n  got  " . substr( json_encode( $got ), 0, 600 ) . "\n";
	}
}
final class Browser {
	public string $nonce = '';
	public array $js     = array();
	public int $code     = 0;
	private string $jar;
	private string $base;
	public function __construct( string $base, string $user = '', string $pass = '' ) {
		$this->base = $base;
		$this->jar  = tempnam( sys_get_temp_dir(), 'wpce' );
		if ( $user ) {
			$this->get( '/wp-login.php' );
			$this->post( '/wp-login.php', array( 'log' => $user, 'pwd' => $pass, 'testcookie' => 1 ) );
		}
	}
	public function open( string $tab = 'export', string $job = '' ): string {
		$html = $this->get( "/wp-admin/tools.php?page=wp-complete-export&tab=$tab" . ( $job ? "&job=$job" : '' ) );
		if ( preg_match( '/var wpce = ({.*?});/', $html, $m ) ) {
			$this->js    = json_decode( $m[1], true );
			$this->nonce = $this->js['nonce'];
		}
		return $html;
	}
	public function get( string $url ): string {
		return $this->send( $url, null );
	}
	public function post( string $url, $data ): string {
		return $this->send( $url, $data );
	}
	/** @return array|int|null The decoded JSON. */
	public function ajax( string $action, array $data = array(), ?string $nonce = null ) {
		return json_decode( $this->post( '/wp-admin/admin-ajax.php', $data + array( 'action' => "wpce_$action", '_ajax_nonce' => $nonce ?? $this->nonce ) ), true );
	}
	public function chunk( string $job, int $offset, string $bytes, bool $last = false ) {
		$f = tempnam( sys_get_temp_dir(), 'wpce' );
		file_put_contents( $f, $bytes );
		$r = $this->ajax( 'upload', array( 'job' => $job, 'offset' => $offset, 'name' => 'x.zip', 'last' => $last ? '1' : '', 'chunk' => new CURLFile( $f, 'application/octet-stream', 'chunk' ) ) );
		unlink( $f );
		return $r;
	}
	public function finish( string $job ) {
		for ( $i = 0; $i < 60; $i++ ) {
			$r = $this->ajax( 'step', array( 'job' => $job ) );
			if ( empty( $r['success'] ) || ! empty( $r['data']['done'] ) ) {
				return $r;
			}
		}
		return null;
	}
	private function send( string $url, $data ): string {
		$c = curl_init( 0 === strpos( $url, 'http' ) ? $url : $this->base . $url );
		curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 60 ) );
		if ( null !== $data ) {
			// A nested list needs form encoding, a file needs multipart.
			curl_setopt( $c, CURLOPT_POSTFIELDS, array_filter( $data, 'is_array' ) ? http_build_query( $data ) : $data );
		}
		$out        = (string) curl_exec( $c );
		$this->code = curl_getinfo( $c, CURLINFO_RESPONSE_CODE );
		unset( $c );
		return $out;
	}
}

$src  = new Browser( 'http://localhost:18084', 'admin', 'admin' );
$page = $src->open();
check( 'export screen', false !== strpos( $page, 'wpce-types' ) );
check( 'possibly private types are marked', 1, preg_match( '/value="form_entry"[^>]* data-sensitive/', $page ) );
check( 'other types are not', 1, preg_match( '/value="promo"(?![^>]*data-sensitive)/', $page ) );
check( 'subscriptions are not offered', false, strpos( $page, 'value="shop_subscription"' ) );
check( 'chunk fits under a 1 MB server limit', (int) $src->js['chunk'] > 0 && $src->js['chunk'] < 1000000 );

// Guards.
$anon = new Browser( 'http://localhost:18084' );
check( 'logged out', $anon->ajax( 'export_start', array( 'post_types' => array( 'promo' ) ), 'x' ), 0 );
check( 'bad nonce', array( $src->ajax( 'export_start', array( 'post_types' => array( 'promo' ) ), 'x' ), $src->code ), array( -1, 403 ) );
$editor = new Browser( 'http://localhost:18085', 'limited', 'limited' );
check( 'no types', $src->ajax( 'export_start' )['success'], false );
foreach ( array( '', '../../..', str_repeat( 'a', 32 ), str_repeat( 'a', 32 ) . "\n" ) as $bad ) {
	check( 'bad job ID ' . json_encode( $bad ), $src->ajax( 'step', array( 'job' => $bad ) )['success'], false );
}

// Export.
$job = $src->ajax( 'export_start', array( 'post_types' => array( 'promo' ), 'media' => 'zip', 'comments' => 1 ) )['data']['job'];
$dl  = static function ( string $html ): string {
	return preg_match( '/href="([^"]*action=wpce_download[^"]*)"/', $html, $m ) ? html_entity_decode( $m[1] ) : '';
};
check( 'unfinished export offers to continue', false !== strpos( $src->open(), 'unfinished' ) );
$r = $src->finish( $job );
check( 'export finished', $r['data']['done'] ?? $r );
$url = $dl( $r['data']['report'] );
check( 'report says so', false !== strpos( $r['data']['report'], 'Export finished' ) );
check( 'a finished export can be stepped again', $src->ajax( 'step', array( 'job' => $job ) )['data']['done'] );
check( 'and its address reopens the report', false !== strpos( $src->open( 'export', $job ), "data-resume=\"$job\"" ) );
$other = $src->ajax( 'export_start', array( 'post_types' => array( 'promo' ) ) )['data']['job'];
$src->get( str_replace( $job, $other, $url ) );
check( 'unfinished download refused', $src->code, 404 );
$anon->get( $url );
check( 'anonymous download refused', $anon->code >= 400 );
$zip = $src->get( $url );
check( 'download is a zip', substr( $zip, 0, 2 ), 'PK' );
$size = (int) $src->js['chunk'];
check( 'the zip needs at least 3 chunks', strlen( $zip ) > 2 * $size );
check( 'delete', array( $src->ajax( 'delete', array( 'job' => $other ) )['success'], $src->ajax( 'delete', array( 'job' => $job ) )['success'], $src->ajax( 'step', array( 'job' => $job ) )['success'] ), array( true, true, false ) );

// Upload to the other site, as an administrator who may not post any HTML.
$dst = $editor;
$dst->open( 'import' );
$r = $dst->chunk( '', 0, 'this is not a zip', true );
check( 'a file that is not an export', $r['success'], false );
$job = $dst->chunk( '', 0, substr( $zip, 0, $size ) )['data']['job'];
check( 'step before start', $dst->ajax( 'step', array( 'job' => $job ) )['success'], false );
check( 'chunk beyond the end', $dst->chunk( $job, 5 * $size, 'x' )['success'], false );
for ( $at = $size; $at < strlen( $zip ); $at += $size ) {
	$last = $at + $size >= strlen( $zip );
	if ( ! $last ) {
		$dst->chunk( $job, $at, substr( $zip, $at, 1000 ) ); // Cut off, then sent again.
	}
	$r = $dst->chunk( $job, $at, substr( $zip, $at, $size ), $last );
	check( "chunk at $at", $r['success'] );
}
$form = $dst->open( 'import', $job );
check( 'review screen', false !== strpos( $form, 'value="promo"' ) );
check( 'warns that HTML will be filtered', false !== strpos( $form, 'may not post unfiltered HTML' ) );
$start = array( 'job' => $job, 'post_types' => array( 'promo' ), 'existing' => 'skip', 'status' => 'keep', 'links' => 1, 'comments' => 1, 'register' => 1, 'acf' => 1 );
check( 'start', $dst->ajax( 'import_start', $start )['success'] );
check( 'start twice', $dst->ajax( 'import_start', $start )['success'], false );
check( 'upload after start', $dst->chunk( $job, 0, 'x' )['success'], false );
$r = $dst->finish( $job );
check( 'import finished', false !== strpos( $r['data']['report'] ?? '', 'Import finished<' ) ?: $r );
check( 'removed HTML is reported', 1, preg_match( '/Promo.*some HTML/', $r['data']['report'] ) );
check( 'report survives a reload', $dst->ajax( 'step', array( 'job' => $job ) )['data']['report'] ?? '', $r['data']['report'] );

// Settings.
$html = $dst->open( 'settings' );
preg_match_all( '/<input[^>]+type="hidden"[^>]+name="([^"]+)"[^>]+value="([^"]*)"/', $html, $m );
$dst->post( '/wp-admin/admin-post.php', array_combine( $m[1], $m[2] ) + array( 'action' => 'wpce_settings', 'meta_keys' => "a = image\nb = nonsense", 'forget' => array( 'post_types:promo' ) ) );
$html = $dst->open( 'settings' );
check( 'settings are kept', false !== strpos( $html, 'a = image' ) );
check( 'bad lines are pointed out', false !== strpos( $html, '<code>b = nonsense</code>' ) );
check( 'type forgotten', false, strpos( $html, 'post_types:promo' ) );
echo $fail ? "$fail of $n failed\n" : "OK, $n checks\n";
exit( $fail ? 1 : 0 );
