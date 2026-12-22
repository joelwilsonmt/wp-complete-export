<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/**
 * An export or import that runs in short resumable steps. State lives in a private,
 * unguessable folder under uploads and is removed a day after its last activity.
 */
final class Job {
	private const HTACCESS = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";

	public string $id;
	public array $state;
	/** @var resource|null */
	private $lock = null;

	private function __construct( string $id, array $state ) {
		$this->id    = $id;
		$this->state = $state;
	}

	public static function root(): string {
		return wp_get_upload_dir()['basedir'] . '/wpce-jobs';
	}

	public static function create( string $type, array $state = array() ): self {
		$root = self::root();
		if ( ! wp_mkdir_p( $root ) ) {
			throw new \RuntimeException( "Could not create $root. Check folder permissions." );
		}
		if ( ! is_file( "$root/.htaccess" ) || self::HTACCESS !== file_get_contents( "$root/.htaccess" ) ) {
			if ( strlen( self::HTACCESS ) !== file_put_contents( "$root/.htaccess", self::HTACCESS ) ) {
				throw new \RuntimeException( "Could not protect $root. Is the disk full?" );
			}
			file_put_contents( "$root/index.html", '' );
		}
		$job = new self(
			bin2hex( random_bytes( 16 ) ),
			$state + array(
				'type'    => $type,
				'phase'   => '',
				'done'    => false,
				'created' => time(),
				'counts'  => array(),
			)
		);
		if ( ! wp_mkdir_p( $job->dir() ) ) {
			throw new \RuntimeException( 'Could not create the job folder.' );
		}
		file_put_contents( $job->dir() . '/index.html', '' );
		$job->save();
		return $job;
	}

	public static function load( string $id, string $type = '' ): self {
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || ! is_file( self::root() . "/$id/state.json" ) ) {
			throw new \RuntimeException( 'This job no longer exists. Start again.' );
		}
		$job        = new self( $id, array() );
		$job->state = $job->read( 'state' );
		if ( $type && $type !== $job->state['type'] ) {
			throw new \RuntimeException( 'Wrong job type.' );
		}
		return $job;
	}

	/** @return self[] Newest first. */
	public static function all( string $type ): array {
		$jobs = array();
		foreach ( (array) glob( self::root() . '/*/state.json' ) as $file ) {
			try {
				$jobs[] = self::load( basename( dirname( $file ) ), $type );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		usort( $jobs, static fn( $a, $b ) => $b->state['created'] <=> $a->state['created'] );
		return $jobs;
	}

	public function dir(): string {
		return self::root() . '/' . $this->id;
	}

	public function save(): void {
		$this->write( 'state', $this->state );
	}

	/** Bulky data kept apart from the state, which is saved constantly. */
	public function write( string $name, array $data ): void {
		$json = Util::json( $data );
		$tmp  = $this->dir() . "/$name.tmp";
		if ( strlen( $json ) !== file_put_contents( $tmp, $json ) || ! rename( $tmp, $this->dir() . "/$name.json" ) ) {
			throw new \RuntimeException( 'Could not save progress. Is the disk full?' );
		}
	}

	public function read( string $name ): array {
		$file = $this->dir() . "/$name.json";
		return is_file( $file ) ? Util::unjson( (string) file_get_contents( $file ) ) : array();
	}

	/** False when another request is already working on this job. */
	public function lock(): bool {
		$busy       = 0;
		$this->lock = fopen( $this->dir() . '/lock', 'c' );
		if ( ! $this->lock || ! flock( $this->lock, LOCK_EX | LOCK_NB, $busy ) ) {
			if ( $busy ) {
				return false;
			}
			throw new \RuntimeException( 'Could not lock the job folder. This server\'s file system may not support locks.' );
		}
		$this->state = $this->read( 'state' );
		return true;
	}

	public function count( string $what, int $n = 1 ): void {
		$this->state['counts'][ $what ] = ( $this->state['counts'][ $what ] ?? 0 ) + $n;
	}

	public function log( string $message, string $level = 'warning' ): void {
		file_put_contents( $this->dir() . '/log.txt', strtoupper( $level ) . ': ' . str_replace( array( "\r", "\n" ), ' ', $message ) . "\n", FILE_APPEND );
	}

	/** Distinct messages, oldest first. Ask for one more than you show to learn whether there are more. */
	public function log_lines( int $max ): array {
		$file = $this->dir() . '/log.txt';
		if ( ! is_file( $file ) ) {
			return array();
		}
		$lines = array();
		$h     = fopen( $file, 'r' );
		while ( count( $lines ) < $max && false !== ( $line = fgets( $h ) ) ) { // phpcs:ignore
			$lines[ rtrim( $line ) ] = true;
		}
		fclose( $h );
		return array_map( 'strval', array_keys( $lines ) );
	}

	public function delete(): void {
		foreach ( (array) glob( $this->dir() . '/*' ) as $file ) {
			@unlink( $file ); // phpcs:ignore
		}
		@rmdir( $this->dir() ); // phpcs:ignore
	}

	/** @param int|string $max_age Seconds since last activity. Cron passes an empty string. */
	public static function cleanup( $max_age = DAY_IN_SECONDS ): void {
		$max_age = is_int( $max_age ) ? $max_age : DAY_IN_SECONDS;
		foreach ( (array) glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$id = basename( $dir );
			if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) {
				continue;
			}
			clearstatcache();
			$times = array_map( 'filemtime', (array) glob( "$dir/*" ) );
			if ( ! $times || time() - max( $times ) >= $max_age ) {
				( new self( $id, array() ) )->delete();
			}
		}
	}

	/** Run $work on this site, or on every site of a network. */
	public static function each_site( bool $network, callable $work ): void {
		if ( ! $network || ! is_multisite() ) {
			$work();
			return;
		}
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site ) {
			switch_to_blog( (int) $site );
			$work();
			restore_current_blog();
		}
	}
}
