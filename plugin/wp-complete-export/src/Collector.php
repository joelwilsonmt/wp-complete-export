<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/** Export side: records every reference the Rewriter finds. Changes nothing. */
final class Collector implements RefMapper {
	/** Persisted between steps. */
	public array $refs;
	private Job $job;
	/** What is being scanned, for warnings. */
	public string $label = '';
	/** What is being scanned, for working out which post types need what: "p:book", "m:12", "t:5" or "*". */
	public string $parent = '*';

	public function __construct( Job $job ) {
		$this->job  = $job;
		$this->refs = $job->read( 'refs' ) + array(
			'media'    => array(), // Queue of attachment IDs, in discovery order.
			'terms'    => array(),
			'seen'     => array(),
			'edges'    => array(), // Child => parents that use it.
			'users'    => array(),
			'posts'    => array(), // Posts that are linked to.
			'exported' => array(),
			'index'    => array(), // Attachment ID => [ attached path, original path, sha1 ].
			'found'    => array(), // Path in content => attachment ID or 0.
			'taxes'    => array(), // Taxonomy => term IDs.
			'hosts'    => array(), // Hosts that files must be downloaded from.
		);
	}

	public function add( string $queue, int $id ): void {
		if ( $id <= 0 ) {
			return;
		}
		$this->used( $queue[0] . ":$id" );
		if ( ! isset( $this->refs['seen'][ $queue ][ $id ] ) ) {
			$this->refs['seen'][ $queue ][ $id ] = 1;
			$this->refs[ $queue ][]              = $id;
		}
	}

	public function used( string $child ): void {
		$this->refs['edges'][ $child ][ $this->parent ] = 1;
	}

	/** Every post type that uses $child, directly or through other terms and media. "*" means always wanted. */
	public function types_using( string $child ): array {
		$types = array();
		$seen  = array( $child => 1 );
		$todo  = array( $child );
		while ( $todo ) {
			foreach ( array_keys( $this->refs['edges'][ array_pop( $todo ) ] ?? array() ) as $parent ) {
				if ( '*' === $parent ) {
					$types['*'] = 1;
				} elseif ( 0 === strpos( $parent, 'p:' ) ) {
					$types[ substr( $parent, 2 ) ] = 1;
				} elseif ( ! isset( $seen[ $parent ] ) ) {
					$seen[ $parent ] = 1;
					$todo[]          = $parent;
				}
			}
		}
		return array_map( 'strval', array_keys( $types ) );
	}

	public function id( string $type, int $id, bool $soft ): ?int {
		if ( 'user' === $type ) {
			$this->refs['users'][ $id ] = 1;
		} elseif ( 'term' === $type ) {
			$this->add( 'terms', $id );
		} else {
			$found = get_post_type( $id );
			if ( 'attachment' === $found ) {
				$this->add( 'media', $id );
			} elseif ( ! $soft && ! $found ) {
				$this->job->log( "{$this->label}: points to $type $id, which does not exist on this site. It will be cleared on import." );
			} elseif ( 'post' === $type && $found ) {
				$this->refs['posts'][ $id ] = 1;
			}
		}
		return null;
	}

	public function upload( string $rel_path ): ?string {
		$id = $this->find( $rel_path );
		if ( $id ) {
			$this->add( 'media', $id );
		} else {
			$this->job->log( "{$this->label}: $rel_path is not in the media library. Its URL will keep pointing at this site." );
		}
		return null;
	}

	public function link( string $rest, bool $relative = false ): ?string {
		if ( preg_match_all( '/[?&;](' . implode( '|', array_keys( Rewriter::LINK_ARGS ) ) . ')=(\d+)/', $rest, $found, PREG_SET_ORDER ) ) {
			foreach ( $found as $m ) {
				$this->id( Rewriter::LINK_ARGS[ $m[1] ], (int) $m[2], true );
			}
		}
		return null;
	}

	private function find( string $path ): int {
		if ( isset( $this->refs['found'][ $path ] ) ) {
			return $this->refs['found'][ $path ];
		}
		$files = Util::attached_files();
		$bare  = (string) preg_replace( '/-\d+x\d+(?=\.\w+$)/', '', $path );
		foreach ( array_unique( array( $path, $bare ) ) as $try ) {
			foreach ( array( '', '-scaled', '-rotated' ) as $suffix ) {
				$name = (string) preg_replace( '/(?=\.\w+$)/', $suffix, $try, 1 );
				if ( isset( $files[ $name ] ) ) {
					return $this->refs['found'][ $path ] = $files[ $name ];
				}
			}
		}
		// Sizes made before an image was edited or replaced. Slow, so the answer is kept either way.
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, f.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->postmeta} f ON f.post_id = m.post_id AND f.meta_key = '_wp_attached_file'
				WHERE m.meta_key IN ('_wp_attachment_metadata','_wp_attachment_backup_sizes') AND m.meta_value LIKE %s",
				'%"' . $wpdb->esc_like( basename( $path ) ) . '"%'
			),
			ARRAY_N
		);
		$id = 0;
		foreach ( $rows as $row ) {
			if ( dirname( $row[1] ) === dirname( $path ) ) {
				$id = (int) $row[0];
				break;
			}
		}
		return $this->refs['found'][ $path ] = $id;
	}
}
