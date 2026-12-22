<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/**
 * Imports a package in passes: every object is created first, and only then are
 * contents filled in, so references resolve whatever order things arrive in.
 */
final class Importer {
	/** Phase => package file list it iterates, or null for a single call. */
	private const PHASES = array(
		'prepare'      => null,
		'terms'        => 'terms',
		'media'        => 'media',
		'create_posts' => 'posts',
		'fill_posts'   => 'posts',
		'settle_posts' => 'posts',
		'fill_terms'   => 'terms',
		'settle_terms' => 'terms',
		'fill_media'   => 'media',
		'finish'       => null,
	);
	private const MAX_ATTEMPTS = 3;

	private Job $job;
	private Package $package;
	private Resolver $resolver;
	private Rewriter $rewriter;
	private array $options;
	private bool $update;
	/** May this user store any HTML? */
	private bool $trusted;
	/** End the current step early. */
	private bool $pause = false;

	/**
	 * @param array{existing:string,status:string,author:int,post_types:string[],links:bool,comments:bool,register:bool,acf:bool} $options
	 */
	public static function begin( Job $job, array $options ): void {
		$package                 = new Package( self::path( $job ) );
		$job->state['options']   = $options;
		$job->state['phase']     = 'prepare';
		$job->state['cursor']    = array( 0, 0 );
		$job->state['attempts']  = array();
		$job->state['done']      = false;
		$job->state['menus']     = array();
		$total                   = 0;
		foreach ( $package->manifest()['types'] as $type => $info ) {
			$total += in_array( (string) $type, $options['post_types'], true ) ? (int) $info['count'] : 0;
		}
		$job->state['total_posts'] = $total;
		$job->state['total_media'] = (int) $package->manifest()['counts']['media'];
		$job->save();
	}

	public static function path( Job $job ): string {
		return (string) ( $job->state['path'] ?? $job->dir() . '/package.zip' );
	}

	public function __construct( Job $job ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$this->job     = $job;
		$this->package = new Package( self::path( $job ) );
		$this->options = $job->state['options'];
		$this->update  = 'update' === $this->options['existing'];
		$this->trusted = Util::trusted();
	}

	/** Work for up to $seconds. True when the import is complete. */
	public function run( float $seconds ): bool {
		if ( $this->job->state['done'] ) {
			return true;
		}
		if ( ! defined( 'WP_IMPORTING' ) ) {
			define( 'WP_IMPORTING', true );
		}
		// Publishing hundreds of old posts must not email subscribers.
		add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );
		add_filter( 'wp_insert_post_empty_content', '__return_false', PHP_INT_MAX );
		wp_defer_term_counting( true );

		$manifest       = $this->package->manifest();
		$this->resolver = new Resolver( $this->job, $this->package );
		$this->rewriter = new Rewriter( $manifest['source'], new Context( (array) $manifest['context'] ), $this->resolver );

		$deadline = microtime( true ) + $seconds;
		try {
			while ( ! $this->job->state['done'] && microtime( true ) < $deadline ) {
				$phase = $this->job->state['phase'];
				$list  = self::PHASES[ $phase ];
				if ( null === $list ) {
					$this->once( $phase );
				} elseif ( ! $this->iterate( $phase, $manifest['files'][ $list ], $deadline ) ) {
					break;
				}
				$this->next_phase();
			}
		} finally {
			wp_defer_term_counting( false );
			remove_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );
			remove_filter( 'wp_insert_post_empty_content', '__return_false', PHP_INT_MAX );
			$this->job->save();
		}
		if ( $this->job->state['done'] && empty( $this->job->state['path'] ) ) {
			@unlink( self::path( $this->job ) ); // phpcs:ignore -- Only once "done" is safely stored.
		}
		return $this->job->state['done'];
	}

	/** Run a phase that is a single call, giving up on it if it keeps crashing. */
	private function once( string $phase ): void {
		$attempt                      = 1 + ( $this->job->state['attempts'][ $phase ] ?? 0 );
		$this->job->state['attempts'] = array( $phase => $attempt );
		$this->job->save();
		if ( $attempt > self::MAX_ATTEMPTS ) {
			$this->failed( "The \"$phase\" step crashed the server " . self::MAX_ATTEMPTS . ' times and was not completed.' );
			return;
		}
		try {
			$this->$phase();
		} catch ( \Throwable $e ) {
			$this->failed( "The \"$phase\" step: " . $e->getMessage() );
		}
	}

	private function failed( string $message ): void {
		$this->job->log( $message, 'error' );
		$this->job->count( 'failed' );
	}

	private function next_phase(): void {
		$phases = array_keys( self::PHASES );
		$i      = array_search( $this->job->state['phase'], $phases, true );
		if ( isset( $phases[ $i + 1 ] ) ) {
			$this->job->state['phase'] = $phases[ $i + 1 ];
		} else {
			$this->job->state['done'] = true;
		}
		$this->job->state['cursor']   = array( 0, 0 );
		$this->job->state['attempts'] = array();
		$this->job->save();
	}

	/** Run $method on each item from the cursor on. False when time runs out first. */
	private function iterate( string $method, array $files, float $deadline ): bool {
		list( $f, $i ) = $this->job->state['cursor'];
		$count         = count( $files );
		for ( ; $f < $count; $f++, $i = 0 ) {
			$items = $this->package->json( $files[ $f ] );
			for ( $n = count( $items ); $i < $n; $i++ ) {
				if ( $this->pause || microtime( true ) >= $deadline ) {
					return false;
				}
				// Saved before the work: if this item kills PHP (say, a huge image running
				// out of memory), it is skipped after a few tries instead of looping forever.
				$attempt                      = 1 + ( $this->job->state['attempts'][ "$f:$i" ] ?? 0 );
				$this->job->state['cursor']   = array( $f, $i );
				$this->job->state['attempts'] = array( "$f:$i" => $attempt );
				$this->job->save();

				$label                 = $this->label( $method, $items[ $i ] );
				$this->resolver->label = $label;
				if ( $attempt > self::MAX_ATTEMPTS ) {
					$this->failed( "$label: crashed the server " . self::MAX_ATTEMPTS . ' times and was skipped. It may be too large for the PHP memory or time limit.' );
					$this->pause = true; // Let the browser see progress before the next item gets a chance to crash.
				} else {
					try {
						$this->$method( $items[ $i ] );
					} catch ( \Throwable $e ) {
						$this->failed( "$label: " . $e->getMessage() );
						$this->resolver->reload(); // The item may exist even though a hook on it failed.
					}
				}
				$this->job->state['cursor'] = array( $f, $i + 1 );
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}
		return true;
	}

	private function label( string $method, array $item ): string {
		$kind = $item['type'] ?? $item['taxonomy'] ?? 'Media';
		return sprintf( '%s "%s"', $kind, $item['title'] ?? $item['name'] );
	}

	/* ------------------------------------------------------------ prepare */

	private function prepare(): void {
		$this->job->state['total_media'] = $this->resolver->count_wanted_media();

		$definitions = $this->definitions();
		if ( $this->options['acf'] ) {
			$this->import_acf( $definitions, array( 'acf-post-type', 'acf-taxonomy' ) );
		}
		if ( $this->options['register'] ) {
			foreach ( Types::adopt( $definitions, $this->update ) as $message ) {
				$this->job->log( $message );
			}
		}
		foreach ( Types::missing( $definitions ) as $kind => $names ) {
			foreach ( $names as $name ) {
				$this->job->log( ( 'post_types' === $kind ? 'Post type' : 'Taxonomy' ) . " \"$name\" is not registered on this site, so its items were skipped." );
			}
		}
	}

	/** Type and field definitions, limited to what the chosen post types use. */
	private function definitions(): array {
		return self::select( $this->package->json( 'data/definitions.json' ), $this->options['post_types'] );
	}

	/** @param string[] $types */
	public static function select( array $all, array $types ): array {
		$used = static fn( $for ) => in_array( '*', (array) $for, true ) || array_intersect( (array) $for, $types );

		$all['post_types'] = array_intersect_key( (array) $all['post_types'], array_flip( $types ) );
		$all['taxonomies'] = array_filter(
			(array) $all['taxonomies'],
			static fn( $args, $name ) => array_intersect( (array) ( $args['object_type'] ?? array() ), $types ) || $used( $all['tax_for'][ $name ] ?? array() ),
			ARRAY_FILTER_USE_BOTH
		);
		$keep = array(
			'acf-post-type'   => static fn( $i ) => isset( $all['post_types'][ $i['post_type'] ?? '' ] ),
			'acf-taxonomy'    => static fn( $i ) => isset( $all['taxonomies'][ $i['taxonomy'] ?? '' ] ),
			'acf-field-group' => static fn( $i ) => $used( $all['acf_for'][ $i['key'] ?? '' ] ?? array() ),
		);
		foreach ( $keep as $kind => $test ) {
			$all['acf'][ $kind ] = array_values( array_filter( array_filter( (array) ( $all['acf'][ $kind ] ?? array() ), 'is_array' ), $test ) );
		}
		return $all;
	}

	/** Adds what is missing. Definitions already here are never overwritten. */
	private function import_acf( array $definitions, array $kinds ): void {
		foreach ( $kinds as $kind ) {
			$is_group = 'acf-field-group' === $kind;
			if ( ! function_exists( $is_group ? 'acf_import_field_group' : 'acf_import_internal_post_type' ) ) {
				continue;
			}
			foreach ( $definitions['acf'][ $kind ] as $item ) {
				$label = 'ACF "' . ( is_string( $item['title'] ?? null ) ? $item['title'] : '?' ) . '"';
				try {
					$problem = Types::acf_problem( $kind, $item );
					if ( $problem ) {
						throw new \RuntimeException( $problem );
					}
					$existing = $is_group ? acf_get_field_group( $item['key'] ) : acf_get_internal_post_type( $item['key'], $kind );
					$resumed  = $existing && ( $this->job->state['acf_started'] ?? '' ) === $item['key'];
					if ( $existing && ! $resumed ) {
						continue;
					}
					$item = $this->clean_acf( $item, $is_group );
					if ( $resumed ) {
						$item['ID'] = $existing['ID']; // A crash left it with only some of its fields.
					}
					$this->job->state['acf_started'] = $item['key'];
					$this->job->save();
					if ( $is_group ) {
						$item['location'] = $this->acf_location( (array) ( $item['location'] ?? array() ), $label );
						acf_import_field_group( $item );
					} else {
						acf_import_internal_post_type( $item, $kind );
					}
					$this->job->state['acf_started'] = '';
					$this->job->count( 'acf' );
				} catch ( \Throwable $e ) {
					$this->failed( "$label: " . $e->getMessage() );
				}
			}
		}
	}

	/** An ID in the file would make ACF overwrite whatever post has that ID here. Callbacks could name any function. */
	private function clean_acf( array $item, bool $is_group ): array {
		$strip = static function ( array $node ) use ( &$strip ): array {
			unset( $node['ID'] );
			foreach ( $node as $k => $v ) {
				if ( is_array( $v ) ) {
					$node[ $k ] = $strip( $v );
				}
			}
			return $node;
		};
		$item  = $strip( $item );
		if ( ! $is_group ) {
			unset( $item['register_meta_box_cb'], $item['meta_box_cb'], $item['meta_box_sanitize_cb'] );
			if ( 'custom' === ( $item['meta_box'] ?? '' ) ) {
				$item['meta_box'] = 'default';
			}
			$item['labels'] = map_deep( (array) ( $item['labels'] ?? array() ), 'sanitize_text_field' );
		}
		return $item;
	}

	/** "Show on page X" rules hold page IDs. */
	private function acf_location( array $location, string $label ): array {
		foreach ( $location as $g => $rules ) {
			foreach ( (array) $rules as $r => $rule ) {
				if ( in_array( $rule['param'] ?? '', array( 'page', 'post', 'page_parent' ), true ) && is_numeric( $rule['value'] ?? '' ) ) {
					$new = $this->resolver->get( 'post', (int) $rule['value'] );
					if ( ! $new ) {
						// These rules must all match, so without this one the set would show the group in the wrong places.
						unset( $location[ $g ] );
						$this->job->log( "$label: a location rule names page $rule[value] from the source site, which was not imported, so that rule was removed. Check where the group appears." );
						break;
					}
					$location[ $g ][ $r ]['value'] = (string) $new;
				}
			}
		}
		return array_values( $location );
	}

	/* -------------------------------------------------------------- terms */

	private function terms( array $term ): void {
		$taxonomy = (string) $term['taxonomy'];
		$source   = (int) $term['id'];
		if ( ! $this->resolver->wanted( 'terms', $source ) ) {
			return;
		}
		if ( ! taxonomy_exists( $taxonomy ) ) {
			$this->job->log( "Taxonomy \"$taxonomy\" is not registered on this site, so its items were skipped." );
			return;
		}
		if ( $this->resolver->get( 'term', $source ) ) {
			$this->job->count( 'terms_existing' );
			return;
		}
		if ( 'nav_menu' === $taxonomy ) {
			$this->job->state['menus'][ $source ] = $term; // See menu().
			return;
		}
		$found = get_term_by( 'slug', $term['slug'], $taxonomy );
		if ( $found ) {
			$this->resolver->adopt( 'term', $source, (int) $found->term_id );
			$this->job->count( 'terms_existing' );
			return;
		}
		$this->create_term( $term );
	}

	/**
	 * Decide where a menu goes when its first item arrives. If that item is already here
	 * (a cloned site), so is its menu. Otherwise make a new one, and never merge into a
	 * local menu that merely shares the name.
	 */
	private function menu( array $post, int $existing_item ): void {
		foreach ( (array) ( $post['terms']['nav_menu'] ?? array() ) as $source ) {
			$term = $this->job->state['menus'][ $source ] ?? null;
			if ( ! $term || $this->resolver->get( 'term', (int) $source ) ) {
				continue;
			}
			$local = $existing_item ? wp_get_object_terms( $existing_item, 'nav_menu', array( 'fields' => 'ids' ) ) : array();
			if ( $local && ! is_wp_error( $local ) ) {
				$this->resolver->adopt( 'term', (int) $source, (int) $local[0] );
			} else {
				$this->create_term( $term );
			}
		}
	}

	private function create_term( array $term ): void {
		$taxonomy = (string) $term['taxonomy'];
		$source   = (int) $term['id'];
		$name     = (string) $term['name'];
		$slug     = (string) $term['slug'];
		if ( 'nav_menu' === $taxonomy && term_exists( $name, 'nav_menu' ) ) {
			$name .= ' (imported ' . wp_date( 'Y-m-d H:i' ) . ')';
			$slug  = '';
		}
		$args = array(
			'slug'   => $slug,
			'parent' => $this->resolver->get( 'term', (int) $term['parent'] ),
		);
		// Marked before any other plugin's hook runs: if one crashes, the retry finishes this term.
		$mark = function ( $id ) use ( $source, &$mark ) {
			remove_action( 'create_term', $mark, PHP_INT_MIN ); // Hooks may create terms of their own.
			update_term_meta( $id, Util::PENDING, 1 );
			update_term_meta( $id, Util::MARKER, $this->resolver->marker( $source ) );
		};
		add_action( 'create_term', $mark, PHP_INT_MIN );
		try {
			$new = wp_insert_term( wp_slash( $name ), $taxonomy, $args );
		} finally {
			remove_action( 'create_term', $mark, PHP_INT_MIN );
		}
		if ( is_wp_error( $new ) ) {
			throw new \RuntimeException( $new->get_error_message() );
		}
		$this->resolver->know( 'term', $source, (int) $new['term_id'] );
		$this->job->count( 'terms' );
	}

	private function fill_terms( array $term ): void {
		$id    = $this->resolver->get( 'term', (int) $term['id'] );
		$local = $id ? get_term( $id, $term['taxonomy'] ) : null;
		if ( $local instanceof \WP_Term ) {
			// Deferred counts live in memory, so a step that was killed lost its share.
			wp_update_term_count_now( array( $local->term_taxonomy_id ), $local->taxonomy );
		}
		$new = $id && get_term_meta( $id, Util::PENDING, true );
		// Terms that were already here belong to this site, even when updating.
		if ( ! $id || ! ( $new || ( $this->update && ! get_term_meta( $id, Util::ADOPTED, true ) ) ) ) {
			return;
		}
		$description = $this->rewriter->content( (string) $term['description'] );
		$args        = array( 'description' => wp_slash( $description ) );
		if ( ! $new && 'nav_menu' !== $term['taxonomy'] ) {
			$args['name'] = wp_slash( $term['name'] );
		}
		if ( is_taxonomy_hierarchical( $term['taxonomy'] ) ) {
			$args['parent'] = $this->resolver->get( 'term', (int) $term['parent'] );
		}
		$result = $this->update_term( $id, $term['taxonomy'], $args );
		if ( is_wp_error( $result ) ) {
			$this->job->log( "{$this->resolver->label}: " . $result->get_error_message() );
		}
		$this->check_html( $description, (string) get_term_field( 'description', $id, $term['taxonomy'], 'raw' ) );
		$this->write_meta( 'term', $id, $term['meta'] );
		update_term_meta( $id, Util::SETTLE, 1 );
		delete_term_meta( $id, Util::PENDING );
	}

	/** A parent and child that swapped places at the source can only be linked once both are filled in. */
	private function settle_terms( array $term ): void {
		$id = $this->resolver->get( 'term', (int) $term['id'] );
		if ( ! $id || ! get_term_meta( $id, Util::SETTLE, true ) ) {
			return;
		}
		$parent = $this->resolver->get( 'term', (int) $term['parent'] );
		if ( is_taxonomy_hierarchical( $term['taxonomy'] ) && $parent !== (int) get_term( $id )->parent ) {
			$this->update_term( $id, $term['taxonomy'], array( 'parent' => $parent ) );
		}
		delete_term_meta( $id, Util::SETTLE );
	}

	/**
	 * WordPress strips most HTML from term descriptions on every save, whoever does it.
	 *
	 * @return array|\WP_Error
	 */
	private function update_term( int $id, string $taxonomy, array $args ) {
		$strict = remove_filter( 'pre_term_description', 'wp_filter_kses' );
		if ( ! $this->trusted ) {
			add_filter( 'pre_term_description', 'wp_filter_post_kses' );
		}
		try {
			return wp_update_term( $id, $taxonomy, $args );
		} finally {
			remove_filter( 'pre_term_description', 'wp_filter_post_kses' );
			if ( $strict ) {
				add_filter( 'pre_term_description', 'wp_filter_kses' );
			}
		}
	}

	/** Report HTML that WordPress removed because this user may not post it. */
	private function check_html( string $wanted, string $stored ): void {
		if ( ! $this->trusted && $wanted !== $stored ) {
			$this->job->log( "{$this->resolver->label}: some HTML (such as iframes, forms or scripts) was removed, because your account may not post unfiltered HTML. A network administrator or WP-CLI can import it intact." );
		}
	}

	/* -------------------------------------------------------------- media */

	private function media( array $item ): void {
		$source = (int) $item['id'];
		if ( ! $this->resolver->wanted( 'media', $source ) ) {
			return;
		}
		$sha1 = $this->resolver->sha1( $source );
		$id   = $this->resolver->get( 'post', $source );
		if ( $id ) {
			if ( '1' === (string) get_post_meta( $id, Util::PENDING, true ) ) {
				$this->release( $source, $id );
				$this->thumbnails( $id ); // An earlier try died while making them.
				$this->job->count( 'media' );
				return;
			}
			$before = (string) get_post_meta( $id, '_wpce_sha1', true );
			if ( ! $this->update || ! $sha1 || ! $before || $before === $sha1 ) {
				if ( $this->update && ! $sha1 ) {
					$this->job->log( 'Some files were not on the source server, so it is not known whether they changed. The copies here were kept.', 'note' );
				}
				$this->job->count( 'media_existing' );
				return;
			}
		} else {
			$id = $this->same_file( $item, $sha1 );
			if ( $id ) {
				$this->resolver->adopt( 'post', $source, $id );
				update_post_meta( $id, '_wpce_sha1', $sha1 );
				$this->job->count( 'media_existing' );
				return;
			}
		}

		$name = sanitize_file_name( wp_basename( (string) $item['file'] ) );
		$tmp  = $this->fetch( $item, $name, $sha1 );
		try {
			$moved = $this->sideload( $item, $name, $tmp );
		} finally {
			if ( is_file( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore
			}
		}
		$id = wp_insert_attachment(
			wp_slash(
				array(
					'post_title'     => $item['title'],
					// The real slug waits for fill_media(), so it cannot take one that a page needs.
					'post_name'      => 'wpce-' . $this->package->manifest()['key'] . "-$source",
					'post_date'      => $item['date'][0],
					'post_date_gmt'  => $item['date'][1],
					'post_mime_type' => $moved['type'],
					'post_author'    => $this->author( (int) $item['author'] ),
					'guid'           => $moved['url'],
					// Written before any hook runs. If one crashes, the retry finishes this attachment.
					'meta_input'     => array(
						Util::PENDING => 1,
						Util::MARKER  => $this->resolver->marker( $source ),
						'_wpce_sha1'  => $sha1,
					),
				)
			),
			$moved['file'],
			0,
			true
		);
		if ( is_wp_error( $id ) ) {
			@unlink( $moved['file'] ); // phpcs:ignore
			throw new \RuntimeException( $id->get_error_message() );
		}
		$this->release( $source, $id );
		$this->resolver->know( 'post', $source, $id );
		$this->job->count( 'media' );
		$this->thumbnails( $id );
	}

	/** Now that the new file is safely here, any older one may stop standing in for it. */
	private function release( int $source, int $id ): void {
		global $wpdb;
		$marker = $this->resolver->marker( $source );
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id <> %d", Util::MARKER, $marker, $id ) ) as $old ) {
			delete_post_meta( (int) $old, Util::MARKER, $marker );
		}
	}

	private function thumbnails( int $id ): void {
		if ( wp_attachment_is_image( $id ) && wp_get_attachment_metadata( $id ) ) {
			wp_update_image_subsizes( $id ); // Makes only the missing ones.
		} else {
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, get_attached_file( $id ) ) );
		}
		update_post_meta( $id, Util::PENDING, 2 ); // File ready, details still to come.
	}

	/** Path of a temporary copy, from the zip or the source site. */
	private function fetch( array $item, string $name, string $sha1 ): string {
		$entry = 'media/' . (int) $item['id'];
		if ( $this->package->has( $entry ) ) {
			$tmp = wp_tempnam( $name );
			try {
				$this->package->copy( $entry, $tmp );
				if ( $sha1 && sha1_file( $tmp ) !== $sha1 ) {
					throw new \RuntimeException( "$name in the zip is damaged." );
				}
			} catch ( \Throwable $e ) {
				@unlink( $tmp ); // phpcs:ignore
				throw $e;
			}
			return $tmp;
		}
		$url  = (string) $item['url'];
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! in_array( $host, (array) $this->package->manifest()['hosts'], true ) || 0 === strpos( gethostbyname( $host ), '169.254.' ) ) {
			throw new \RuntimeException( "$url is not on one of the hosts this export lists, so it was not downloaded." );
		}
		$tmp = download_url( $url, 60 );
		if ( is_wp_error( $tmp ) ) {
			throw new \RuntimeException( "could not download $url (" . $tmp->get_error_message() . ')' );
		}
		if ( $sha1 && sha1_file( $tmp ) !== $sha1 ) {
			$this->job->log( "{$this->resolver->label}: the downloaded file differs from the original. A CDN may have recompressed it. Check that it looks right." );
		}
		return $tmp;
	}

	/** Checks the real file type against what this site allows, and avoids name clashes. */
	private function sideload( array $item, string $name, string $tmp ): array {
		$path   = (string) $item['file'];
		$folder = preg_match( '~^(?:woocommerce_uploads/)?(\d{4}/\d{2})/~', $path, $m ) ? $m[1] : null;
		$paid   = 0 === strpos( $path, 'woocommerce_uploads/' );
		$secret = static function ( $dir ) {
			$sub = '/woocommerce_uploads' . $dir['subdir'];
			return array( 'path' => $dir['basedir'] . $sub, 'url' => $dir['baseurl'] . $sub, 'subdir' => $sub ) + $dir;
		};
		if ( $paid ) {
			// Paid downloads must not land where anyone can fetch them.
			$base = wp_get_upload_dir()['basedir'] . '/woocommerce_uploads';
			if ( ! class_exists( 'WooCommerce' ) || ! is_file( "$base/.htaccess" ) ) {
				throw new \RuntimeException( "$name is a paid WooCommerce download, and this site has no protected folder for it. Activate WooCommerce and import again." );
			}
			add_filter( 'upload_dir', $secret );
		} elseif ( ! $folder && '.' !== dirname( $path ) ) {
			$this->job->log( 'Files from the source folder "' . dirname( $path ) . '" were moved to the normal uploads folder. If that folder was protected, protect them here too.', 'note' );
		}
		$upload = array(
			'name'     => $name,
			'tmp_name' => $tmp,
			'size'     => filesize( $tmp ),
			'error'    => 0,
		);
		try {
			$moved = wp_handle_sideload( $upload, array( 'test_form' => false ), $folder );
		} finally {
			remove_filter( 'upload_dir', $secret );
		}
		if ( isset( $moved['error'] ) ) {
			throw new \RuntimeException( "$name was not accepted: $moved[error]" );
		}
		return $moved;
	}

	/** Sites cloned from each other already share files: reuse those with the same path and contents. */
	private function same_file( array $item, string $sha1 ): int {
		$id = Util::attached_files()[ $item['attached'] ] ?? 0;
		if ( ! $id || $this->is_marked( $id ) ) {
			return 0;
		}
		$file = Util::original_file( $id );
		if ( $sha1 && $file && is_file( $file ) ) {
			return sha1_file( $file ) === $sha1 ? $id : 0;
		}
		// Offloaded media: there is no file to compare, so go by everything else.
		$post = get_post( $id );
		return $post && $post->post_date === $item['date'][0] && $post->post_name === $item['name'] ? $id : 0;
	}

	/** Has this source site's import already claimed it? Markers from other sites do not count. */
	private function is_marked( int $id ): bool {
		$prefix = $this->package->manifest()['key'] . ':';
		foreach ( (array) get_post_meta( $id, Util::MARKER ) as $marker ) {
			if ( 0 === strpos( (string) $marker, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	private function fill_media( array $item ): void {
		$id  = $this->resolver->get( 'post', (int) $item['id'] );
		$new = $id && get_post_meta( $id, Util::PENDING, true );
		if ( ! $id || ! $this->resolver->wanted( 'media', (int) $item['id'] ) || ! ( $new || ( $this->update && ! get_post_meta( $id, Util::ADOPTED, true ) ) ) ) {
			return;
		}
		$parent = $this->resolver->get( 'post', (int) $item['parent'] );
		$status = 'private' === $item['status'] ? 'private' : 'inherit';
		if ( 'inherit' === $status && ! $parent && ! $item['visible'] ) {
			$status = 'private';
			$this->job->log( "{$this->resolver->label}: belonged to an unpublished post that is not here, so it was imported as private." );
		}
		$content = $this->rewriter->content( (string) $item['content'] );
		$result  = wp_update_post(
			wp_slash(
				array(
					'ID'            => $id,
					'post_title'    => $item['title'],
					'post_name'     => $item['name'],
					'post_excerpt'  => $this->rewriter->content( (string) $item['caption'] ),
					'post_content'  => $content,
					'post_status'   => $status,
					'post_password' => $item['password'],
					'post_date'     => $item['date'][0],
					'post_date_gmt' => $item['date'][1],
					'post_author'   => $this->author( (int) $item['author'] ),
					'post_parent'   => $parent,
				)
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( $result->get_error_message() );
		}
		$this->check_html( $content, (string) get_post_field( 'post_content', $id, 'raw' ) );
		$this->write_meta( 'post', $id, $item['meta'], 'attachment' );
		$this->write_terms( $id, $item['terms'] );
		delete_post_meta( $id, Util::PENDING );
	}

	/* -------------------------------------------------------------- posts */

	private function wanted( array $post ): bool {
		return in_array( $post['type'], $this->options['post_types'], true ) && post_type_exists( $post['type'] ) && Types::is_allowed( $post['type'] );
	}

	private function create_posts( array $post ): void {
		if ( ! $this->wanted( $post ) || $this->resolver->get( 'post', (int) $post['id'] ) ) {
			return;
		}
		$id = $this->same_post( $post );
		if ( 'nav_menu_item' === $post['type'] ) {
			$this->menu( $post, $id );
		}
		if ( ! $id ) {
			// Stays a draft until it is complete, so an interrupted import never publishes half a post.
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'     => $post['type'],
						'post_title'    => $post['title'],
						'post_status'   => 'draft', // No slug yet: at the top level it could clash with an unrelated page.
						'post_date'     => $post['date'][0],
						'post_date_gmt' => $post['date'][1],
						'post_author'   => $this->author( (int) $post['author'] ),
						// Written before any hook runs. If one crashes, the retry finishes this post.
						'meta_input'    => array(
							Util::PENDING => 1,
							Util::MARKER  => $this->resolver->marker( (int) $post['id'] ),
						),
					)
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				throw new \RuntimeException( $id->get_error_message() );
			}
			$this->resolver->know( 'post', (int) $post['id'], $id );
			return;
		}
		$this->resolver->adopt( 'post', (int) $post['id'], $id );
	}

	/** An unmarked post that is clearly the same one, as on sites cloned from each other. */
	private function same_post( array $post ): int {
		global $wpdb;
		$column = '' !== $post['name'] ? 'post_name' : 'post_title';
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT ID FROM {$wpdb->posts} p WHERE post_type = %s AND $column = %s AND post_date = %s AND post_status NOT IN ('trash','auto-draft')
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value LIKE %s ) ORDER BY ID LIMIT 1",
				$post['type'],
				$post[ 'post_name' === $column ? 'name' : 'title' ],
				$post['date'][0],
				Util::MARKER,
				$wpdb->esc_like( $this->package->manifest()['key'] . ':' ) . '%'
			)
		);
	}

	private function fill_posts( array $post ): void {
		if ( ! $this->wanted( $post ) ) {
			return;
		}
		$id  = $this->resolver->get( 'post', (int) $post['id'] );
		$new = $id && get_post_meta( $id, Util::PENDING, true );
		if ( ! $id ) {
			return; // Creating it failed, which is already in the report.
		}
		if ( ! $new && ! $this->update ) {
			$this->job->count( 'skipped' );
			return;
		}
		$post = (array) apply_filters( 'wpce_import_post', $post, $id );

		if ( ! $new ) {
			// WordPress stores the new state on update. Store the current one too, as an undo.
			wp_save_post_revision( $id );
		}
		$this->write_meta( 'post', $id, $post['meta'], $post['type'] );
		$this->write_terms( $id, $post['terms'] );

		$status = (string) $post['status'];
		if ( ! get_post_status_object( $status ) ) {
			$this->job->log( "{$this->resolver->label}: its status \"$status\" does not exist here, so it was imported as a draft." );
			$status = 'draft';
		}
		if ( 'draft' === $this->options['status'] && 'nav_menu_item' !== $post['type'] ) {
			$status = 'draft';
		}
		$content = $this->rewriter->content( (string) $post['content'] );
		$dates   = array(
			'post_modified'     => $post['modified'][0],
			'post_modified_gmt' => $post['modified'][1],
		);
		$keep    = static fn( $data ) => array_merge( $data, $dates );
		$no_revs = static fn() => 0;
		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
		if ( $new ) {
			add_filter( 'wp_revisions_to_keep', $no_revs, PHP_INT_MAX );
		}
		try {
			$result = wp_insert_post(
				wp_slash(
					array(
						'ID'                    => $id,
						'post_type'             => $post['type'],
						'post_title'            => $post['title'],
						'post_content'          => $content,
						'post_excerpt'          => $this->rewriter->content( (string) $post['excerpt'] ),
						'post_content_filtered' => $this->rewriter->content( (string) $post['filtered'] ),
						'post_status'           => $status,
						'post_password'         => $post['password'],
						'post_name'             => $post['name'],
						'post_date'             => $post['date'][0],
						'post_date_gmt'         => $post['date'][1],
						'post_author'           => $this->author( (int) $post['author'] ),
						'post_parent'           => $post['parent'] ? (int) $this->resolver->id( 'post', (int) $post['parent'], false ) : 0,
						'menu_order'            => $post['order'],
						'comment_status'        => $post['comment'],
						'ping_status'           => $post['ping'],
						'post_mime_type'        => $post['mime'],
						// Left out, WordPress would replace the categories with the default one.
						'post_category'         => $this->local_terms( (array) ( $post['terms']['category'] ?? array() ) ),
					)
				),
				true
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
			remove_filter( 'wp_revisions_to_keep', $no_revs, PHP_INT_MAX );
		}
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( $result->get_error_message() );
		}
		$this->check_html( $content, (string) get_post_field( 'post_content', $id, 'raw' ) );
		if ( ! empty( $post['sticky'] ) ) {
			stick_post( $id );
		} elseif ( ! $new && 'post' === $post['type'] ) {
			unstick_post( $id );
		}
		if ( $this->options['comments'] ) {
			$this->write_comments( $id, $post['comments'] );
		}
		// After the filter above, which may have changed them.
		update_post_meta( $id, Util::SETTLE, wp_slash( array( (string) $post['name'], (int) $post['parent'] ) ) );
		delete_post_meta( $id, Util::PENDING );
		$this->job->count( $new ? 'created' : 'updated' );
		do_action( 'wpce_post_imported', $id, $post );
	}

	/**
	 * Slugs and parents are checked against posts that may themselves be about to change,
	 * for example when two pages swapped slugs. Once all are filled in, put them right.
	 */
	private function settle_posts( array $post ): void {
		global $wpdb;
		$id     = $this->wanted( $post ) ? $this->resolver->get( 'post', (int) $post['id'] ) : 0;
		$wanted = $id ? get_post_meta( $id, Util::SETTLE, true ) : '';
		if ( ! is_array( $wanted ) ) {
			return;
		}
		list( $name, $parent ) = $wanted;

		$now    = get_post( $id );
		$parent = $this->resolver->get( 'post', (int) $parent );
		$slug   = $now->post_name;
		if ( '' !== $name && ( $slug !== $name || $parent !== (int) $now->post_parent ) ) {
			$slug = wp_unique_post_slug( $name, $id, $now->post_status, $now->post_type, $parent );
		}
		if ( $slug !== $now->post_name || $parent !== (int) $now->post_parent ) {
			$wpdb->update( $wpdb->posts, array( 'post_name' => $slug, 'post_parent' => $parent ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		if ( '' !== $name && $slug !== $name ) {
			$this->job->log( "{$this->resolver->label}: the slug \"$name\" is taken here, so it became \"$slug\"." );
		}
		delete_post_meta( $id, Util::SETTLE );
	}

	private function author( int $source ): int {
		$user = $this->resolver->user( $source );
		return $user ? $user : (int) $this->options['author'];
	}

	private function write_meta( string $type, int $id, array $rows, string $subtype = '' ): void {
		$pairs = array();
		foreach ( $rows as $row ) {
			$key = (string) $row[0];
			if ( Util::is_skipped_meta( $key ) ) {
				continue; // Never let a package point an attachment at an arbitrary file.
			}
			$value = Util::decode( (string) $row[1], $ok );
			if ( $ok ) {
				$pairs[] = array( $key, $value );
			}
		}
		$pairs = $this->rewriter->meta( $subtype ? "$type:$subtype" : $type, $pairs );
		$keys  = array_values( array_unique( array_column( $pairs, 0 ) ) );
		// Also drop keys an earlier import wrote that are now gone at the source, but
		// leave alone anything this site added itself.
		$before = (array) get_metadata( $type, $id, '_wpce_keys', true );
		foreach ( array_unique( array_merge( $keys, array_filter( $before ) ) ) as $key ) {
			delete_metadata( $type, $id, wp_slash( $key ) );
		}
		foreach ( $pairs as $pair ) {
			if ( '_thumbnail_id' === $pair[0] && ! $pair[1] ) {
				continue;
			}
			add_metadata( $type, $id, wp_slash( $pair[0] ), Util::slash( $this->trusted ? $pair[1] : Util::kses( $pair[1] ) ) );
		}
		update_metadata( $type, $id, '_wpce_keys', wp_slash( $keys ) );
		$this->write_pods( $type, $id, $pairs );
	}

	/** Pods reads relationships and files from its own table, not from meta. */
	private function write_pods( string $type, int $id, array $pairs ): void {
		if ( ! function_exists( 'pods_api' ) ) {
			return;
		}
		$pod = null;
		foreach ( $pairs as $pair ) {
			if ( 0 !== strpos( $pair[0], '_pods_' ) || ! is_array( $pair[1] ) ) {
				continue;
			}
			if ( null === $pod ) {
				$name = 'term' === $type ? get_term( $id )->taxonomy : get_post_type( $id );
				$pod  = pods_api()->load_pod( array( 'name' => $name ), false );
				if ( ! $pod ) {
					return;
				}
			}
			$field = $pod['fields'][ substr( $pair[0], 6 ) ] ?? null;
			if ( $field ) {
				pods_api()->save_relationships( $id, array_map( 'intval', $pair[1] ), $pod, $field );
			}
		}
	}

	private function write_terms( int $id, array $terms ): void {
		foreach ( $terms as $taxonomy => $ids ) {
			if ( taxonomy_exists( (string) $taxonomy ) ) {
				wp_set_object_terms( $id, $this->local_terms( $ids ), (string) $taxonomy );
			}
		}
	}

	/** @return int[] */
	private function local_terms( array $ids ): array {
		return array_values( array_filter( array_map( fn( $t ) => $this->resolver->get( 'term', (int) $t ), $ids ) ) );
	}

	private function write_comments( int $post_id, array $comments ): void {
		global $wpdb;
		$prefix = $this->package->manifest()['key'] . ':';
		$done   = array(); // Marker => comment ID.
		$local  = array(); // Comments without a marker, as on a cloned site.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT c.comment_ID, c.comment_date_gmt, c.comment_author, c.comment_content, m.meta_value FROM {$wpdb->comments} c LEFT JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = %s AND m.meta_value LIKE %s WHERE c.comment_post_ID = %d ORDER BY c.comment_ID DESC", Util::MARKER, $wpdb->esc_like( $prefix ) . '%', $post_id ) ) as $row ) {
			if ( null !== $row->meta_value ) {
				$done[ $row->meta_value ] = (int) $row->comment_ID;
			} else {
				$local[ "$row->comment_date_gmt|$row->comment_author|" . md5( $row->comment_content ) ] = (int) $row->comment_ID;
			}
		}
		$gone = $done;
		foreach ( $comments as $comment ) {
			if ( ! in_array( $comment['comment_type'], Util::comment_types(), true ) ) {
				continue;
			}
			$marker = $prefix . (int) $comment['comment_ID'];
			unset( $gone[ $marker ] );
			$pairs = array();
			foreach ( (array) $comment['meta'] as $row ) {
				$value = Util::decode( (string) $row[1], $ok );
				if ( $ok && ! Util::is_skipped_meta( (string) $row[0] ) ) {
					$pairs[] = array( (string) $row[0], $value );
				}
			}
			$pairs = $this->rewriter->meta( 'comment', $pairs );
			$data  = array(
				'comment_post_ID'      => $post_id,
				'comment_parent'       => $done[ $prefix . (int) $comment['comment_parent'] ] ?? 0,
				'user_id'              => $this->resolver->user( (int) $comment['user_id'] ),
				// Visitors wrote these, so no HTML beyond what a post may hold, whoever imports them.
				'comment_author'       => sanitize_text_field( $comment['comment_author'] ),
				'comment_author_url'   => esc_url_raw( $comment['comment_author_url'] ),
				'comment_content'      => wp_kses_post( $this->rewriter->content( (string) $comment['comment_content'] ) ),
				'comment_date'         => $comment['comment_date'],
				'comment_date_gmt'     => $comment['comment_date_gmt'],
				'comment_karma'        => (int) $comment['comment_karma'],
				'comment_approved'     => 1,
				'comment_type'         => $comment['comment_type'],
				'comment_author_email' => '',
				'comment_author_IP'    => '',
				'comment_agent'        => '',
			);
			$id    = $done[ $marker ] ?? 0;
			if ( ! $id ) {
				$twin = "$data[comment_date_gmt]|$data[comment_author]|";
				$id   = $local[ $twin . md5( $comment['comment_content'] ) ] ?? $local[ $twin . md5( $data['comment_content'] ) ] ?? 0;
				if ( $id ) {
					add_comment_meta( $id, Util::MARKER, $marker );
					$done[ $marker ] = $id;
					continue;
				}
				$meta = array( Util::MARKER => $marker );
				foreach ( $pairs as $pair ) {
					$meta[ wp_slash( $pair[0] ) ] = Util::slash( Util::kses( $pair[1] ) );
				}
				$id = (int) wp_insert_comment( wp_slash( $data ) + array( 'comment_meta' => $meta ) );
				if ( ! $id ) {
					$this->failed( "{$this->resolver->label}: comment " . (int) $comment['comment_ID'] . ' could not be saved.' );
					continue;
				}
				$done[ $marker ] = $id;
				$this->job->count( 'comments' );
			} else {
				$data = array_diff_key( $data, array_flip( array( 'comment_author_email', 'comment_author_IP', 'comment_agent', 'comment_approved' ) ) );
				wp_update_comment( wp_slash( array( 'comment_ID' => $id ) + $data ) );
				foreach ( $pairs as $pair ) {
					update_comment_meta( $id, wp_slash( $pair[0] ), Util::slash( Util::kses( $pair[1] ) ) );
				}
			}
		}
		if ( $gone ) {
			$this->job->log( "{$this->resolver->label}: " . count( $gone ) . ' comment(s) imported earlier are no longer public on the source site. They were kept here; remove them if you want to.' );
		}
	}

	/* ------------------------------------------------------------- finish */

	private function finish(): void {
		if ( $this->options['acf'] ) {
			$this->import_acf( $this->definitions(), array( 'acf-field-group' ) );
		}
		foreach ( $this->job->state['menus'] as $source => $term ) {
			if ( ! $this->resolver->get( 'term', (int) $source ) ) {
				$this->job->log( "Menu \"$term[name]\" was not imported, because none of its items were." );
			}
		}
		// Builders cache CSS built from the old IDs.
		try {
			if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			}
			if ( class_exists( '\FLBuilderModel' ) ) {
				\FLBuilderModel::delete_asset_cache_for_all_posts();
			}
		} catch ( \Throwable $e ) {
			$this->job->log( 'Page builder cache was not cleared: ' . $e->getMessage() . '. Clear it from the builder\'s own settings.' );
		}
		if ( in_array( 'product', $this->options['post_types'], true ) ) {
			$this->job->log( 'Products: run "Product lookup tables" under WooCommerce > Status > Tools so sorting and filtering work.', 'note' );
		}
		do_action( 'wpce_import_finished', $this->job->state );
	}
}
