<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only zip writer. ZipArchive copies the whole archive on every close(), so
 * building a multi-gigabyte export across many short requests with it is quadratic.
 * This only ever appends, and resumes from the last saved state after a crash.
 */
final class ZipWriter {
	private const MAX32 = 0xFFFFFFFF;

	private string $path;
	/** @var resource */
	private $zip;
	/** @var resource */
	private $dir;
	private int $offset;
	private int $dir_size;
	private int $entries;
	/** Offsets from here up use zip64. Tests lower it. */
	private int $limit;

	public function __construct( string $path, array $state = array(), int $limit = self::MAX32 ) {
		$this->path     = $path;
		$this->limit    = $limit;
		$this->offset   = (int) ( $state['offset'] ?? 0 );
		$this->dir_size = (int) ( $state['dir_size'] ?? 0 );
		$this->entries  = (int) ( $state['entries'] ?? 0 );
		$this->zip      = $this->open( $path, $this->offset );
		$this->dir      = $this->open( "$path.dir", $this->dir_size );
	}

	/** Anything past the saved size was written by a step that never finished. */
	private function open( string $path, int $size ) {
		$h = fopen( $path, 'c+b' );
		if ( $h && fstat( $h )['size'] < $size ) {
			throw new \RuntimeException( 'The export file is shorter than expected. Start the export again.' );
		}
		if ( ! $h || ! ftruncate( $h, $size ) || 0 !== fseek( $h, $size ) ) {
			throw new \RuntimeException( "Could not write $path" );
		}
		return $h;
	}

	public function state(): array {
		fflush( $this->zip );
		fflush( $this->dir );
		return array(
			'offset'   => $this->offset,
			'dir_size' => $this->dir_size,
			'entries'  => $this->entries,
		);
	}

	public function add_string( string $name, string $data ): void {
		$packed = gzdeflate( $data );
		$this->header( $name, 8, crc32( $data ), strlen( $packed ), strlen( $data ) );
		$this->write( $this->zip, $packed );
		$this->offset += strlen( $packed );
	}

	/**
	 * Stored, not deflated: images are already compressed.
	 *
	 * @throws \InvalidArgumentException When only this file is at fault, so the export can go on without it.
	 */
	public function add_file( string $name, string $file ): void {
		$size = is_readable( $file ) ? filesize( $file ) : false;
		if ( false === $size || $size >= self::MAX32 ) {
			throw new \InvalidArgumentException( 'the file is unreadable or larger than 4 GB' );
		}
		$in = fopen( $file, 'rb' );
		if ( ! $in ) {
			throw new \InvalidArgumentException( 'the file is unreadable' );
		}
		$this->header( $name, 0, (int) hexdec( hash_file( 'crc32b', $file ) ), $size, $size );
		$copied = stream_copy_to_stream( $in, $this->zip );
		fclose( $in );
		if ( $copied !== $size ) {
			throw new \RuntimeException( 'Could not copy the whole file. Is the disk full?' );
		}
		$this->offset += $size;
	}

	private function header( string $name, int $method, int $crc, int $packed, int $size ): void {
		$common = pack( 'vvvvVVVvv', 0x0800, $method, 0, 0x21, $crc, $packed, $size, strlen( $name ), 0 );
		$local  = "PK\x03\x04" . pack( 'v', 20 ) . $common . $name;

		$big     = $this->offset >= $this->limit;
		$extra   = $big ? pack( 'vvP', 1, 8, $this->offset ) : '';
		$common  = substr( $common, 0, -2 ) . pack( 'v', strlen( $extra ) );
		$central = "PK\x01\x02" . pack( 'vv', 45, $big ? 45 : 20 ) . $common
			. pack( 'vvvVV', 0, 0, 0, 0, $big ? self::MAX32 : $this->offset ) . $name . $extra;

		$this->write( $this->zip, $local );
		$this->write( $this->dir, $central );
		$this->offset   += strlen( $local );
		$this->dir_size += strlen( $central );
		++$this->entries;
	}

	/** Complete the zip. Call close() only after the job is saved as done, so a crash in between can resume. */
	public function finish(): void {
		rewind( $this->dir );
		if ( stream_copy_to_stream( $this->dir, $this->zip ) !== $this->dir_size ) {
			throw new \RuntimeException( 'Could not write the export file. Is the disk full?' );
		}
		$end = '';
		$big = $this->offset + $this->dir_size >= $this->limit || $this->entries >= 0xFFFF;
		if ( $big ) {
			$end = "PK\x06\x06" . pack( 'PvvVVPPPP', 44, 45, 45, 0, 0, $this->entries, $this->entries, $this->dir_size, $this->offset )
				. "PK\x06\x07" . pack( 'VPV', 0, $this->offset + $this->dir_size, 1 );
		}
		$n    = $big ? 0xFFFF : $this->entries;
		$end .= "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, $n, $n, $big ? self::MAX32 : $this->dir_size, $big ? self::MAX32 : $this->offset, 0 );
		$this->write( $this->zip, $end );
		if ( ! fflush( $this->zip ) ) {
			throw new \RuntimeException( 'Could not write the export file. Is the disk full?' );
		}
	}

	public function close(): void {
		fclose( $this->zip );
		fclose( $this->dir );
		unlink( "$this->path.dir" );
	}

	private function write( $handle, string $data ): void {
		if ( strlen( $data ) !== fwrite( $handle, $data ) ) {
			throw new \RuntimeException( 'Could not write the export file. Is the disk full?' );
		}
	}
}
