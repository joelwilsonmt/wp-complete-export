<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/**
 * Export and import post types with their media.
 */
final class Cli {
	/**
	 * Export post types to a zip.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<types>]
	 * : Comma-separated post types. Default: all, except non-public ones that may hold private records.
	 *
	 * --output=<file>
	 * : Where to write the zip.
	 *
	 * [--media=<mode>]
	 * : Bundle files in the zip, or only link to them.
	 * ---
	 * default: zip
	 * options:
	 *   - zip
	 *   - url
	 * ---
	 *
	 * [--status=<status>]
	 * : Export every status, or only published posts without a password.
	 * ---
	 * default: all
	 * options:
	 *   - all
	 *   - publish
	 * ---
	 *
	 * [--unused-media]
	 * : Include media library files that the posts do not use.
	 *
	 * [--[no-]comments]
	 * : Include comments. On by default.
	 */
	public function export( array $args, array $assoc ): void {
		$this->guard(
			function () use ( $assoc ) {
				$available = Types::available();
				if ( isset( $assoc['post_type'] ) ) {
					$types = $this->types( $assoc['post_type'], array_keys( $available ), 'exportable post types with content' );
				} else {
					$types = array_keys( array_filter( $available, static fn( $t ) => ! $t['sensitive'] ) );
					$left  = array_diff( array_keys( $available ), $types );
					if ( $left ) {
						\WP_CLI::warning( 'Left out, because they are not public and may hold private records: ' . implode( ', ', $left ) . '. Name them in --post_type to include them.' );
					}
				}
				$output = (string) $assoc['output'];
				if ( ! is_dir( dirname( $output ) ) || ! wp_is_writable( is_file( $output ) ? $output : dirname( $output ) ) ) {
					throw new \RuntimeException( "Cannot write to $output" );
				}
				$job = Exporter::start(
					array(
						'post_types'   => $types,
						'media'        => $assoc['media'] ?? 'zip',
						'status'       => $assoc['status'] ?? 'all',
						'comments'     => (bool) ( $assoc['comments'] ?? true ),
						'unused_media' => ! empty( $assoc['unused-media'] ),
					)
				);
				try {
					( new Exporter( $job ) )->run( PHP_INT_MAX );
					if ( ! copy( $job->dir() . '/package.zip', $output ) ) {
						throw new \RuntimeException( "Could not write $output" );
					}
					$this->report( $job, "Exported to $output" );
				} finally {
					$job->delete();
				}
			}
		);
	}

	/**
	 * Import a zip made by the export command or the admin screen.
	 *
	 * If PHP crashes, run the same command again to continue.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The zip.
	 *
	 * [--post_type=<types>]
	 * : Only these post types. Default: all in the zip.
	 *
	 * [--existing=<mode>]
	 * : What to do with posts that were imported before.
	 * ---
	 * default: skip
	 * options:
	 *   - skip
	 *   - update
	 * ---
	 *
	 * [--status=<status>]
	 * : Keep each post's status, or import everything as drafts.
	 * ---
	 * default: keep
	 * options:
	 *   - keep
	 *   - draft
	 * ---
	 *
	 * [--author=<id>]
	 * : User for posts whose author has no account here. Default: the first administrator.
	 *
	 * [--[no-]links]
	 * : Point links to the source site at this one. On by default.
	 *
	 * [--[no-]comments]
	 * : Import comments. On by default.
	 *
	 * [--[no-]register]
	 * : Register post types and taxonomies this site lacks. On by default.
	 *
	 * [--[no-]acf]
	 * : Import ACF field groups this site lacks. On by default.
	 */
	public function import( array $args, array $assoc ): void {
		$this->guard(
			function () use ( $args, $assoc ) {
				$path = realpath( $args[0] );
				if ( ! $path ) {
					throw new \RuntimeException( "$args[0] does not exist." );
				}
				$types   = array_map( 'strval', array_keys( ( new Package( $path ) )->manifest()['types'] ) );
				$admins  = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) );
				$author  = (int) ( $assoc['author'] ?? $admins[0] ?? 0 );
				if ( ! get_userdata( $author ) ) {
					throw new \RuntimeException( "User $author does not exist." );
				}
				$options = array(
					'existing'   => $assoc['existing'] ?? 'skip',
					'status'     => $assoc['status'] ?? 'keep',
					'author'     => $author,
					'post_types' => isset( $assoc['post_type'] ) ? $this->types( $assoc['post_type'], $types, 'in this export' ) : $types,
					'links'      => (bool) ( $assoc['links'] ?? true ),
					'comments'   => (bool) ( $assoc['comments'] ?? true ),
					'register'   => (bool) ( $assoc['register'] ?? true ),
					'acf'        => (bool) ( $assoc['acf'] ?? true ),
				);
				// The same command after a crash carries on, so an item that crashes PHP is eventually skipped.
				$run = md5( $path . filemtime( $path ) . wp_json_encode( $options ) );
				$job = null;
				foreach ( Job::all( 'import' ) as $old ) {
					if ( $run === ( $old->state['run'] ?? '' ) && ! $old->state['done'] ) {
						$job = $old;
						\WP_CLI::log( 'Continuing the import that was interrupted.' );
						break;
					}
				}
				if ( ! $job ) {
					$job = Job::create( 'import', array( 'path' => $path, 'run' => $run ) );
					Importer::begin( $job, $options );
				}
				if ( ! $job->lock() ) {
					throw new \RuntimeException( 'This import is already running.' );
				}
				try {
					while ( ! ( new Importer( $job ) )->run( PHP_INT_MAX ) ) {
						continue; // Paused after skipping an item that kept crashing.
					}
					$this->report( $job, 'Import finished' );
				} finally {
					$job->delete();
				}
			}
		);
	}

	/** @return string[] */
	private function types( string $list, array $known, string $where ): array {
		$types   = array_values( array_filter( array_map( 'trim', explode( ',', $list ) ) ) );
		$unknown = array_diff( $types, $known );
		if ( $unknown ) {
			throw new \RuntimeException( 'Not ' . $where . ': ' . implode( ', ', $unknown ) . '. Choose from: ' . implode( ', ', $known ) );
		}
		return $types;
	}

	private function guard( callable $work ): void {
		try {
			$work();
		} catch ( \Throwable $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
	}

	private function report( Job $job, string $message ): void {
		foreach ( $job->log_lines( PHP_INT_MAX ) as $line ) {
			\WP_CLI::log( $line );
		}
		foreach ( $job->state['counts'] as $what => $n ) {
			\WP_CLI::log( "$what: $n" );
		}
		$failed = $job->state['counts']['failed'] ?? 0;
		$failed ? \WP_CLI::warning( "$message, with $failed failed item(s)." ) : \WP_CLI::success( "$message." );
	}
}
