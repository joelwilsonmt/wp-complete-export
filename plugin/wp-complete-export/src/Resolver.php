<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/** Import side: translates source IDs and URLs to this site's. */
final class Resolver implements RefMapper {
	private Job $job;
	private string $key;
	private bool $links;
	/** @var string[] Post types chosen for this import. */
	private array $types;
	private string $source_home;
	/** @var array<string,array<int,int>> post|term => source ID => local ID. Attachments are posts. */
	private array $map = array();
	/** @var array<int,int> Source user ID => local user ID. */
	private array $users = array();
	/** @var array{media:array,terms:array} Facts about everything in the package. */
	private array $index;
	/** @var array<int,bool> Source posts that are linked to but not in the package. */
	private array $outside;
	/** @var array<string,int> File path on the source => attachment source ID. */
	private array $paths = array();
	/** @var array<string,bool> Paths that are the full-size file. */
	private array $full = array();
	/** What is being filled in, for the report. */
	public string $label = '';

	public function __construct( Job $job, Package $package ) {
		$manifest          = $package->manifest();
		$this->job         = $job;
		$this->key         = (string) $manifest['key'];
		$this->source_home = untrailingslashit( (string) $manifest['source']['homes'][0] );
		$this->links       = ! empty( $job->state['options']['links'] );
		$this->types       = $job->state['options']['post_types'];
		$this->index       = $package->json( 'data/index.json' );
		$this->outside     = array_fill_keys( $this->index['outside'], true );
		$this->reload();

		foreach ( $package->json( 'data/users.json' ) as $id => $user ) {
			$local = get_user_by( 'slug', (string) ( $user['slug'] ?? '' ) );
			if ( $local ) {
				$this->users[ (int) $id ] = (int) $local->ID;
			}
		}
		foreach ( $this->index['media'] as $id => $item ) {
			foreach ( $item['full'] as $path ) {
				$this->paths[ $path ] = (int) $id;
				$this->full[ $path ]  = true;
			}
		}
		foreach ( $this->index['media'] as $id => $item ) {
			foreach ( $item['paths'] as $path ) {
				$this->paths += array( $path => (int) $id );
			}
		}
	}

	/**
	 * Read the ID map from the markers rather than job state: this survives crashes and
	 * automatically includes everything earlier imports brought over. If two carry the same
	 * marker, a crash interrupted a replacement, and the newer one is right.
	 */
	public function reload(): void {
		global $wpdb;
		$like = $wpdb->esc_like( $this->key . ':' ) . '%';
		$rows = array(
			'post' => $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_value, m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status <> 'trash' WHERE m.meta_key = %s AND m.meta_value LIKE %s ORDER BY m.post_id", Util::MARKER, $like ), ARRAY_N ),
			'term' => $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_value, m.term_id FROM {$wpdb->termmeta} m JOIN {$wpdb->terms} t ON t.term_id = m.term_id WHERE m.meta_key = %s AND m.meta_value LIKE %s ORDER BY m.term_id", Util::MARKER, $like ), ARRAY_N ),
		);
		foreach ( $rows as $type => $list ) {
			$this->map[ $type ] = array();
			foreach ( $list as $row ) {
				$this->map[ $type ][ (int) substr( $row[0], strlen( $this->key ) + 1 ) ] = (int) $row[1];
			}
		}
	}

	public function marker( int $source_id ): string {
		return $this->key . ':' . $source_id;
	}

	public function get( string $type, int $source_id ): int {
		return $this->map[ $type ][ $source_id ] ?? 0;
	}

	/** Use a mapping whose marker is already stored. */
	public function know( string $type, int $source_id, int $local_id ): void {
		$this->map[ $type ][ $source_id ] = $local_id;
	}

	/** Mark an object that was already here. It may also carry markers from other source sites. */
	public function adopt( string $type, int $source_id, int $local_id ): void {
		foreach ( (array) get_metadata( $type, $local_id, Util::MARKER ) as $marker ) {
			if ( 0 === strpos( (string) $marker, $this->key . ':' ) ) {
				delete_metadata( $type, $local_id, Util::MARKER, $marker );
			}
		}
		update_metadata( $type, $local_id, Util::ADOPTED, 1 );
		add_metadata( $type, $local_id, Util::MARKER, $this->marker( $source_id ) );
		$this->know( $type, $source_id, $local_id );
	}

	/** Do the chosen post types use this item? @param string $kind media|terms. */
	public function wanted( string $kind, int $source_id ): bool {
		$item = $this->index[ $kind ][ $source_id ] ?? null;
		$for  = 'media' === $kind ? ( $item['for'] ?? array( '*' ) ) : ( $item ?? array( '*' ) );
		return in_array( '*', $for, true ) || array_intersect( $for, $this->types );
	}

	public function count_wanted_media(): int {
		return count( array_filter( array_keys( $this->index['media'] ), fn( $id ) => $this->wanted( 'media', (int) $id ) ) );
	}

	public function sha1( int $source_id ): string {
		return (string) ( $this->index['media'][ $source_id ]['sha1'] ?? '' );
	}

	public function user( int $source_id ): int {
		return $this->users[ $source_id ] ?? 0;
	}

	public function id( string $type, int $id, bool $soft ): ?int {
		if ( 'user' === $type ) {
			$new = $this->user( $id );
		} elseif ( 'term' === $type ) {
			$new = $this->get( 'term', $id );
		} else {
			// A guessed image field may just hold a number, so it only counts if the
			// export found an image behind it. The same goes for a guessed post.
			if ( $soft && 'attachment' === $type && ! isset( $this->index['media'][ $id ] ) ) {
				return null;
			}
			$new = $this->get( 'post', $id );
			if ( ! $new && $soft && 'post' === $type && ! isset( $this->outside[ $id ] ) && ! isset( $this->index['media'][ $id ] ) ) {
				return null;
			}
		}
		if ( ! $new ) {
			$this->job->log( "{$this->label}: $type $id from the source site is not available here, so that reference was cleared." );
		}
		return $new;
	}

	public function upload( string $rel_path ): ?string {
		$local = $this->get( 'post', $this->paths[ $rel_path ] ?? 0 );
		if ( ! $local ) {
			$this->job->log( "{$this->label}: $rel_path was not imported, so its URL still points at the source site." );
			return null;
		}
		$url = (string) wp_get_attachment_url( $local );
		if ( isset( $this->full[ $rel_path ] ) || ! preg_match( '/-(\d+)x(\d+)\.\w+$/', $rel_path, $m ) ) {
			return $url;
		}
		$size = self::size( (array) wp_get_attachment_metadata( $local ), (int) $m[1], (int) $m[2] );
		return $size ? trailingslashit( dirname( $url ) ) . $size : $url;
	}

	/** This site may generate different sizes: use the exact one, else the next larger of the same shape, else full size. */
	public static function size( array $meta, int $width, int $height ): string {
		$best       = '';
		$best_width = PHP_INT_MAX;
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			$w = (int) ( $size['width'] ?? 0 );
			$h = (int) ( $size['height'] ?? 0 );
			if ( $w === $width && $h === $height ) {
				return (string) $size['file'];
			}
			if ( $w >= $width && $w < $best_width && $h && $height && abs( $w / $h - $width / $height ) < 0.02 ) {
				$best       = (string) $size['file'];
				$best_width = $w;
			}
		}
		return $best;
	}

	public function link( string $rest, bool $relative = false ): ?string {
		if ( ! $this->links ) {
			return null;
		}
		$lost = '';
		$new  = (string) preg_replace_callback(
			'/([?&;](' . implode( '|', array_keys( Rewriter::LINK_ARGS ) ) . ')=)(\d+)/',
			function ( $m ) use ( &$lost ) {
				$type  = Rewriter::LINK_ARGS[ $m[2] ];
				$local = 'user' === $type ? $this->user( (int) $m[3] ) : $this->get( $type, (int) $m[3] );
				if ( ! $local ) {
					$lost = "$m[2]=$m[3]";
				}
				return $m[1] . $local;
			},
			$rest
		);
		if ( '' !== $lost ) {
			// The same number here would be some unrelated page.
			$this->job->log( "{$this->label}: a link uses $lost, which was not imported, so it still points at the source site." );
			return $relative ? $this->source_home . $rest : null;
		}
		return untrailingslashit( home_url() ) . $new;
	}
}
