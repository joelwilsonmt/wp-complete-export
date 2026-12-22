<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/** Reads an export zip. Entries are read one at a time; nothing is ever extracted wholesale. */
final class Package {
	public const FORMAT = 2;

	private \ZipArchive $zip;
	private array $manifest;

	public function __construct( string $path ) {
		if ( ! class_exists( \ZipArchive::class ) ) {
			throw new \RuntimeException( 'Importing needs the PHP zip extension. Ask your host to enable it.' );
		}
		$this->zip = new \ZipArchive();
		if ( true !== $this->zip->open( $path, \ZipArchive::RDONLY ) ) {
			throw new \RuntimeException( 'This file is not a readable zip. The upload may be incomplete.' );
		}
		$this->manifest = $this->has( 'manifest.json' ) ? $this->json( 'manifest.json' ) : array();
		if ( 'wp-complete-export' !== ( $this->manifest['generator'] ?? '' ) ) {
			throw new \RuntimeException( 'This zip was not made by WP Complete Export.' );
		}
		if ( self::FORMAT !== ( $this->manifest['format'] ?? 0 ) ) {
			throw new \RuntimeException( 'This export was made by a different version of the plugin. Update both sites and export again.' );
		}
		// A package may only speak for the site it names, or an update could overwrite another site's posts.
		if ( self::key( (string) ( $this->manifest['source']['homes'][0] ?? '' ) ) !== ( $this->manifest['key'] ?? '' ) ) {
			throw new \RuntimeException( 'This export is damaged: its source site does not match its key.' );
		}
	}

	/** Identifies the source site in markers, so repeat imports recognise their own objects. */
	public static function key( string $home ): string {
		return substr( md5( Util::no_scheme( $home ) ), 0, 12 );
	}

	public function manifest(): array {
		return $this->manifest;
	}

	public function has( string $name ): bool {
		return false !== $this->zip->locateName( $name );
	}

	public function json( string $name ): array {
		$data = $this->zip->getFromName( $name );
		if ( false === $data ) {
			throw new \RuntimeException( "The export is damaged: $name is missing." );
		}
		return Util::unjson( $data );
	}

	public function copy( string $name, string $to ): void {
		$in  = $this->zip->getStream( $name );
		$out = fopen( $to, 'wb' );
		if ( ! $in || ! $out ) {
			throw new \RuntimeException( "Could not read $name from the export." );
		}
		$copied = stream_copy_to_stream( $in, $out );
		fclose( $in );
		$closed = fclose( $out );
		if ( ! $closed || $copied !== $this->zip->statName( $name )['size'] ) {
			throw new \RuntimeException( "Could not copy all of $name. Is the disk full?" );
		}
	}
}
