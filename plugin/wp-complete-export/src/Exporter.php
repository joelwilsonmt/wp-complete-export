<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

final class Exporter {
	private const BATCH = 50;
	/** Tries on one item before it is skipped: a full batch, then twice on its own. */
	private const MAX_ATTEMPTS = 3;
	/** What a visitor could see. Emails, IPs and user agents stay behind. */
	private const COMMENT_FIELDS = array( 'comment_ID', 'comment_author', 'comment_author_url', 'comment_date', 'comment_date_gmt', 'comment_content', 'comment_karma', 'comment_approved', 'comment_type', 'comment_parent', 'user_id' );
	/** Who used or may use a coupon. */
	private const COUPON_PRIVATE = array( '_used_by', 'customer_email', 'usage_count' );

	private Job $job;
	private Context $context;
	private Collector $collector;
	private Rewriter $rewriter;
	private ZipWriter $zip;
	private float $deadline = 0;

	/**
	 * @param array{post_types:string[],media:string,status:string,comments:bool,unused_media:bool} $options
	 */
	public static function start( array $options ): Job {
		$options['post_types'] = array_values( array_filter( $options['post_types'], static fn( $t ) => post_type_exists( $t ) && Types::is_allowed( $t ) ) );
		if ( ! $options['post_types'] ) {
			throw new \RuntimeException( 'Choose at least one post type.' );
		}
		$home     = wp_parse_url( home_url(), PHP_URL_HOST );
		$problems = array();
		$rules    = FieldRules::build( $problems );
		$job      = Job::create(
			'export',
			array(
				'options'     => $options,
				'phase'       => 'posts',
				'cursor'      => 0,
				'attempt'     => 0,
				'singly'      => 0,
				'media_total' => 0,
				'files'       => array( 'posts' => array(), 'terms' => array(), 'media' => array() ),
				'filename'    => sanitize_file_name( $home . '-' . ( count( $options['post_types'] ) > 3 ? 'export' : implode( '-', $options['post_types'] ) ) . '-' . wp_date( 'Y-m-d-His' ) . '.zip' ),
				'total'       => self::total( $options ),
			)
		);
		$job->write( 'context', array( 'rules' => $rules ) );
		foreach ( $problems as $problem ) {
			$job->log( $problem );
		}
		return $job;
	}

	public static function source(): array {
		$uploads = wp_get_upload_dir();
		return array(
			'homes'   => array_values( array_unique( array( home_url(), site_url() ) ) ),
			/** Add CDN or old uploads URLs that also appear in content. */
			'uploads' => array_values( array_unique( (array) apply_filters( 'wpce_upload_urls', array( $uploads['baseurl'], content_url( 'uploads' ) ) ) ) ),
		);
	}

	public function __construct( Job $job ) {
		$this->job       = $job;
		$this->context   = new Context( $job->read( 'context' ), array( $this, 'acf_type' ) );
		$this->collector = new Collector( $job );
		$this->rewriter  = new Rewriter( self::source(), $this->context, $this->collector );
	}

	/** Seamless clones store "field_<clone>_field_<original>". */
	public function acf_type( string $key ): string {
		$field = $this->acf_field( $key );
		$this->collector->used( 'a:' . ( $field['key'] ?? $key ) );
		return $field ? (string) $field['type'] : '';
	}

	private function acf_field( string $key ): ?array {
		if ( ! function_exists( 'acf_get_field' ) ) {
			return null;
		}
		$field = acf_get_field( $key );
		if ( ! $field && ( $pos = strrpos( $key, 'field_' ) ) ) { // phpcs:ignore
			$field = acf_get_field( substr( $key, $pos ) );
		}
		return $field ? $field : null;
	}

	/** Work for up to $seconds. True when the export is complete. */
	public function run( float $seconds ): bool {
		if ( $this->job->state['done'] ) {
			return true;
		}
		$this->deadline = microtime( true ) + $seconds;
		$this->zip      = new ZipWriter( $this->job->dir() . '/package.zip', $this->job->state['zip'] ?? array() );
		do {
			$phase = $this->job->state['phase'];
			// Counted before the work. If this kills PHP, the next try takes one item at a
			// time, and an item that keeps failing is skipped instead of repeating forever.
			$attempt = ++$this->job->state['attempt'];
			if ( $attempt > 1 ) {
				$this->job->state['singly'] = self::BATCH;
			}
			if ( 'finish' === $phase && $attempt > self::MAX_ATTEMPTS ) {
				throw new \RuntimeException( 'The export could not be completed. The server runs out of memory or time while writing the summary.' );
			}
			$this->job->save();
			$this->$phase( $attempt > self::MAX_ATTEMPTS );
			$this->job->state['attempt'] = 0;
			$this->save( $phase );
		} while ( ! $this->job->state['done'] && microtime( true ) < $this->deadline );
		return $this->job->state['done'];
	}

	private function save( string $phase ): void {
		if ( 'posts' === $phase || 'references' === $phase ) {
			// Written first: after a crash, repeating a batch over newer references is harmless.
			$this->job->write( 'refs', $this->collector->refs );
			$this->job->write( 'context', $this->context->to_array() );
			$this->job->state['media_total'] = count( $this->collector->refs['media'] );
		}
		if ( ! $this->job->state['done'] ) {
			$this->job->state['zip'] = $this->zip->state();
			$this->job->save();
			return;
		}
		$this->job->save();
		$this->zip->close();
		foreach ( array( 'refs', 'context' ) as $name ) {
			@unlink( $this->job->dir() . "/$name.json" ); // phpcs:ignore
		}
	}

	private function batch(): int {
		return $this->job->state['singly'] > 0 ? 1 : self::BATCH;
	}

	private function worked( int $n ): void {
		$this->job->state['singly'] = max( 0, $this->job->state['singly'] - $n );
	}

	private function published_only(): bool {
		return 'publish' === $this->job->state['options']['status'];
	}

	private static function where( array $options ): string {
		global $wpdb;
		$in     = implode( ',', array_map( static fn( $t ) => $wpdb->prepare( '%s', $t ), $options['post_types'] ) );
		$status = 'publish' === $options['status'] ? "= 'publish' AND post_password = ''" : "NOT IN ('auto-draft','trash')";
		return "post_type IN ($in) AND post_status $status";
	}

	private static function total( array $options ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE " . self::where( $options ) ); // phpcs:ignore
	}

	private function write( string $kind, array $items ): void {
		if ( $items ) {
			$name = sprintf( 'data/%s-%05d.json', $kind, count( $this->job->state['files'][ $kind ] ) + 1 );
			$this->zip->add_string( $name, Util::json( $items ) );
			$this->job->state['files'][ $kind ][] = $name;
			$this->job->count( $kind, count( $items ) );
		}
	}

	/** Run $method on each input until time is short. One bad item must not stop the rest. */
	private function each( array $inputs, callable $method, bool $skip, int &$done ): array {
		$items = array();
		foreach ( $inputs as $input ) {
			if ( $done && microtime( true ) >= $this->deadline ) {
				break;
			}
			++$done;
			$name = is_object( $input ) ? sprintf( '%s %d "%s"', $input->post_type, $input->ID, $input->post_title ) : "Item $input";
			if ( $skip ) {
				$this->job->log( "$name: crashed the server " . self::MAX_ATTEMPTS . ' times and was left out. It may be too large for the PHP memory or time limit.', 'error' );
				$this->job->count( 'failed' );
				continue;
			}
			try {
				$item = $method( $input );
				if ( $item ) {
					$items[] = $item;
				}
			} catch ( \Throwable $e ) {
				$this->job->log( "$name: " . $e->getMessage(), 'error' );
				$this->job->count( 'failed' );
			}
		}
		$this->worked( $done );
		return $items;
	}

	/* -------------------------------------------------------------- phases */

	private function posts( bool $skip ): void {
		global $wpdb;
		$where = self::where( $this->job->state['options'] );
		$limit = $this->batch();
		// phpcs:ignore WordPress.DB.PreparedSQL
		$posts = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE $where AND ID > %d ORDER BY ID LIMIT %d", $this->job->state['cursor'], $limit ) );
		if ( $posts ) {
			$done = 0;
			$this->write( 'posts', $this->each( $posts, array( $this, 'post' ), $skip, $done ) );
			$this->job->state['cursor'] = (int) $posts[ $done - 1 ]->ID;
			return;
		}
		if ( $this->job->state['options']['unused_media'] ) {
			$this->collector->parent = '*';
			$public                  = $this->published_only()
				? "AND a.post_status <> 'private' AND a.post_password = '' AND ( a.post_parent = 0 OR EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = a.post_parent AND p.post_status = 'publish' AND p.post_password = '' ) )"
				: '';
			foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} a WHERE a.post_type = 'attachment' AND a.post_status <> 'trash' $public ORDER BY ID" ) as $id ) { // phpcs:ignore
				$this->collector->add( 'media', (int) $id );
			}
		}
		$this->job->state['phase']      = 'references';
		$this->job->state['done_media'] = 0;
		$this->job->state['done_terms'] = 0;
	}

	private function post( object $post ): array {
		$id   = (int) $post->ID;
		$item = array(
			'id'       => $id,
			'type'     => $post->post_type,
			'title'    => $post->post_title,
			'content'  => $post->post_content,
			'excerpt'  => $post->post_excerpt,
			'filtered' => $post->post_content_filtered,
			'status'   => $post->post_status,
			'password' => $post->post_password,
			'name'     => $post->post_name,
			'date'     => array( $post->post_date, $post->post_date_gmt ),
			'modified' => array( $post->post_modified, $post->post_modified_gmt ),
			'author'   => (int) $post->post_author,
			'parent'   => (int) $post->post_parent,
			'order'    => (int) $post->menu_order,
			'comment'  => $post->comment_status,
			'ping'     => $post->ping_status,
			'mime'     => $post->post_mime_type,
			'sticky'   => 'post' === $post->post_type && is_sticky( $id ),
			'meta'     => $this->rows( 'post', $id ),
			'terms'    => $this->terms_of( $id, $post->post_type ),
			'comments' => $this->job->state['options']['comments'] ? $this->comments( $id ) : array(),
		);
		$this->collector->label  = sprintf( '%s %d "%s"', $post->post_type, $id, $post->post_title );
		$this->collector->parent = 'p:' . $post->post_type;
		if ( 'shop_coupon' === $post->post_type ) {
			$emails       = get_post_meta( $id, 'customer_email', true );
			$item['meta'] = array_values( array_filter( $item['meta'], static fn( $row ) => ! in_array( $row[0], self::COUPON_PRIVATE, true ) ) );
			if ( $emails ) {
				$item['status'] = 'draft';
				$this->job->log( "{$this->collector->label}: was limited to certain email addresses, which are not exported. It will arrive as a draft so that nobody else can use it." );
			}
		}
		$item = (array) apply_filters( 'wpce_export_post', $item, $post );

		// Scanned after the filter, so anything it added is collected too.
		foreach ( array( 'content', 'excerpt', 'filtered' ) as $field ) {
			$this->rewriter->content( (string) $item[ $field ] );
		}
		$this->collector->refs['users'][ $item['author'] ] = 1;
		if ( $item['parent'] ) {
			$this->collector->id( 'post', $item['parent'], false );
		}
		$item['meta'] = $this->scan( 'post:' . $post->post_type, $item['meta'] );
		foreach ( $item['terms'] as $ids ) {
			foreach ( $ids as $term ) {
				$this->collector->add( 'terms', $term );
			}
		}
		foreach ( $item['comments'] as $i => $comment ) {
			$this->rewriter->content( $comment['comment_content'] );
			$item['comments'][ $i ]['meta'] = $this->scan( 'comment', $comment['meta'] );
			if ( $comment['user_id'] ) {
				$this->collector->refs['users'][ (int) $comment['user_id'] ] = 1;
			}
		}
		$this->collector->refs['exported'][ $id ] = 1;
		$this->job->count( 'type:' . $post->post_type );
		return $item;
	}

	private function rows( string $object, int $id ): array {
		return array_map( static fn( $row ) => array( $row[0], (string) $row[1] ), Util::raw_meta( $object, $id ) );
	}

	/** Collect references from raw rows. Returns the rows that can travel. */
	private function scan( string $object, array $rows ): array {
		$keep  = array();
		$pairs = array();
		foreach ( $rows as $row ) {
			$value = Util::decode( $row[1], $ok );
			if ( ! $ok ) {
				$this->job->log( "{$this->collector->label}: meta \"$row[0]\" holds a PHP object or broken data and was skipped." );
				continue;
			}
			$keep[]  = $row;
			$pairs[] = array( $row[0], $value );
		}
		$this->rewriter->meta( $object, $pairs );
		return $keep;
	}

	private function terms_of( int $id, string $type ): array {
		$out = array();
		foreach ( get_object_taxonomies( $type ) as $taxonomy ) {
			$ids = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids', 'orderby' => 'term_order' ) );
			if ( ! is_wp_error( $ids ) ) {
				$out[ $taxonomy ] = array_map( 'intval', $ids );
			}
		}
		return $out;
	}

	private function comments( int $id ): array {
		global $wpdb;
		$out   = array();
		$types = implode( ',', array_map( static fn( $t ) => $wpdb->prepare( '%s', $t ), Util::comment_types() ) );
		/** Comment meta to include. An allowlist, because Akismet and others store emails and IPs there. */
		$keys = (array) apply_filters( 'wpce_comment_meta_keys', array( 'rating', 'verified' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_approved = '1' AND comment_type IN ($types) ORDER BY comment_ID", $id ), ARRAY_A );
		foreach ( $rows as $row ) {
			$meta        = $this->rows( 'comment', (int) $row['comment_ID'] );
			$row         = array_intersect_key( $row, array_flip( self::COMMENT_FIELDS ) );
			$row['meta'] = array_values( array_filter( $meta, static fn( $m ) => in_array( $m[0], $keys, true ) ) );
			$out[]       = $row;
		}
		return $out;
	}

	/** Terms and media can reference each other, so work both queues until neither grows. */
	private function references( bool $skip ): void {
		$state = &$this->job->state;
		foreach ( array( 'terms' => 'term', 'media' => 'media' ) as $queue => $method ) {
			$ids = array_slice( $this->collector->refs[ $queue ], $state[ "done_$queue" ], $this->batch() );
			if ( $ids ) {
				$done = 0;
				$this->write( $queue, $this->each( $ids, array( $this, $method ), $skip, $done ) );
				$state[ "done_$queue" ] += $done;
				return;
			}
		}
		$state['phase']  = 'files';
		$state['cursor'] = 0;
	}

	private function term( int $id ): ?array {
		$term = get_term( $id );
		if ( ! $term instanceof \WP_Term ) {
			$this->job->log( "Term $id is referenced but does not exist on this site." );
			return null;
		}
		$this->collector->label  = "$term->taxonomy term \"$term->name\"";
		$this->collector->parent = "t:$id";
		$this->collector->add( 'terms', $term->parent );
		$this->collector->refs['taxes'][ $term->taxonomy ][ $id ] = 1;
		$this->rewriter->content( $term->description );
		return array(
			'id'          => $id,
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
			'parent'      => $term->parent,
			'meta'        => $this->scan( 'term', $this->rows( 'term', $id ) ),
		);
	}

	private function media( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post ) {
			return null;
		}
		$this->collector->label  = "Media $id \"$post->post_title\"";
		$this->collector->parent = "m:$id";
		$attached                = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( $this->published_only() && ( 'private' === $post->post_status || '' !== $post->post_password || 0 === strpos( $attached, 'woocommerce_uploads/' ) ) ) {
			$this->job->log( "{$this->collector->label}: is private or a paid download, so it was left out of this \"Published only\" export." );
			return null;
		}
		$this->collector->refs['users'][ (int) $post->post_author ] = 1;
		$file   = $this->local_file( $id );
		$folder = '.' === dirname( $attached ) ? '' : dirname( $attached ) . '/';
		$name   = wp_basename( $file ? $file : $attached );
		$url    = (string) wp_get_attachment_url( $id );
		if ( ! $file && ! $url ) {
			$this->job->log( "{$this->collector->label}: the file is missing and was skipped." );
			return null;
		}
		$url  = trailingslashit( dirname( $url ) ) . rawurlencode( rawurldecode( $name ) );
		$sha1 = $file ? (string) sha1_file( $file ) : '';
		$this->rewriter->content( $post->post_excerpt );
		$this->rewriter->content( $post->post_content );
		$terms = $this->terms_of( $id, 'attachment' );
		foreach ( $terms as $ids ) {
			foreach ( $ids as $term ) {
				$this->collector->add( 'terms', $term );
			}
		}
		$this->collector->refs['index'][ $id ] = array( $attached, $folder . $name, $sha1 );
		$this->collector->refs['hosts'][ strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ] = 1;
		return array(
			'id'       => $id,
			'title'    => $post->post_title,
			'caption'  => $post->post_excerpt,
			'content'  => $post->post_content,
			'name'     => $post->post_name,
			'date'     => array( $post->post_date, $post->post_date_gmt ),
			'author'   => (int) $post->post_author,
			'parent'   => (int) $post->post_parent,
			'status'   => $post->post_status,
			'visible'  => 'publish' === get_post_status( $post ),
			'password' => $post->post_password,
			'mime'     => $post->post_mime_type,
			'attached' => $attached,
			'file'     => $folder . $name,
			'url'      => $url,
			'meta'     => $this->scan( 'post:attachment', $this->rows( 'post', $id ) ),
			'terms'    => $terms,
		);
	}

	/** Empty when the file is not on this server, or when its path leads outside uploads. */
	private function local_file( int $id ): string {
		$file = Util::original_file( $id );
		if ( ! $file || ! is_file( $file ) ) {
			return '';
		}
		$base = (string) realpath( wp_get_upload_dir()['basedir'] );
		if ( 0 !== strpos( (string) realpath( $file ), $base . DIRECTORY_SEPARATOR ) ) {
			$this->job->log( "Media $id: its file is outside the uploads folder and was not read." );
			return '';
		}
		return $file;
	}

	/** Bundle one file per call, so progress is saved between large files. */
	private function files( bool $skip ): void {
		$state = &$this->job->state;
		$queue = array_keys( $this->collector->refs['index'] );
		$i     = (int) $state['cursor'];
		if ( 'zip' !== $state['options']['media'] || $i >= count( $queue ) ) {
			$state['phase'] = 'finish';
			return;
		}
		$state['cursor'] = $i + 1;
		$id              = (int) $queue[ $i ];
		$label           = "Media $id (" . $this->collector->refs['index'][ $id ][1] . ')';
		if ( $skip ) {
			$this->job->log( "$label: crashed the server " . self::MAX_ATTEMPTS . ' times and was not bundled.', 'error' );
			$this->job->count( 'failed' );
			return;
		}
		$file = $this->local_file( $id );
		$tmp  = '';
		if ( ! $file ) {
			// Offloaded to S3 or similar: fetch it so the package is self-contained.
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$tmp = download_url( (string) wp_get_attachment_url( $id ), 60 );
			if ( is_wp_error( $tmp ) ) {
				$this->job->log( "$label: not found on this server and could not be downloaded (" . $tmp->get_error_message() . ').' );
				return;
			}
			$state['hashes'][ $id ] = (string) sha1_file( $tmp );
		}
		try {
			$this->zip->add_file( "media/$id", $tmp ? $tmp : $file );
			$this->job->count( 'files' );
		} catch ( \InvalidArgumentException $e ) {
			$this->job->log( "$label: " . $e->getMessage() . ', so it was not bundled. The import will try to download it instead.' );
		} finally {
			if ( $tmp ) {
				@unlink( $tmp ); // phpcs:ignore
			}
		}
	}

	private function finish(): void {
		$state = &$this->job->state;
		$refs  = $this->collector->refs;
		$users = array();
		foreach ( array_keys( $refs['users'] ) as $id ) {
			$user = get_userdata( (int) $id );
			if ( $user ) {
				// The public author slug only, because exports may be shared.
				$users[ $id ] = array( 'slug' => $user->user_nicename );
			}
		}
		$outside = array_keys( array_diff_key( $refs['posts'], $refs['exported'] ) );
		$by_type = array();
		foreach ( $outside as $id ) {
			$by_type[ get_post_type( (int) $id ) ][] = $id;
		}
		foreach ( $by_type as $type => $ids ) {
			$this->job->log( sprintf( 'Content links to %d "%s" item(s) that are not in this export (IDs %s). Export them too, or import them first, to keep those links.', count( $ids ), $type, implode( ', ', array_slice( $ids, 0, 20 ) ) ) );
		}

		// What the import needs on every step, in one small file.
		$paths = array();
		foreach ( $refs['found'] as $path => $id ) {
			if ( $id ) {
				$paths[ $id ][] = (string) $path;
			}
		}
		$index = array( 'media' => array(), 'terms' => array(), 'outside' => $outside );
		foreach ( $refs['index'] as $id => $item ) {
			$index['media'][ $id ] = array(
				'full'  => array_values( array_unique( array( $item[0], $item[1] ) ) ),
				'paths' => $paths[ $id ] ?? array(),
				'sha1'  => $item[2] ? $item[2] : ( $state['hashes'][ $id ] ?? '' ),
				'for'   => $this->collector->types_using( "m:$id" ),
			);
		}
		$definitions            = Types::definitions( $state['options']['post_types'], array_map( 'strval', array_keys( $refs['taxes'] ) ) );
		$definitions['tax_for'] = array();
		foreach ( $refs['taxes'] as $taxonomy => $ids ) {
			$for = array();
			foreach ( array_keys( $ids ) as $id ) {
				$index['terms'][ $id ] = $this->collector->types_using( "t:$id" );
				$for                  += array_flip( $index['terms'][ $id ] );
			}
			$definitions['tax_for'][ $taxonomy ] = array_map( 'strval', array_keys( $for ) );
		}
		$definitions += $this->acf_definitions( $definitions );
		$this->zip->add_string( 'data/index.json', Util::json( $index ) );
		$this->zip->add_string( 'data/users.json', Util::json( $users ) );
		$this->zip->add_string( 'data/definitions.json', Util::json( $definitions ) );

		$types = array();
		foreach ( $state['options']['post_types'] as $type ) {
			$types[ $type ] = array(
				'label' => get_post_type_object( $type )->labels->name ?? $type,
				'count' => $state['counts'][ "type:$type" ] ?? 0,
			);
		}
		$this->zip->add_string(
			'manifest.json',
			Util::json(
				array(
					'generator'  => 'wp-complete-export',
					'format'     => Package::FORMAT,
					'version'    => VERSION,
					'created'    => gmdate( 'c' ),
					'name'       => get_bloginfo( 'name' ),
					'key'        => Package::key( home_url() ),
					'source'     => self::source(),
					'media_mode' => $state['options']['media'],
					'hosts'      => array_values( array_filter( array_map( 'strval', array_keys( $refs['hosts'] ) ) ) ),
					'types'      => $types,
					'counts'     => array( 'media' => $state['counts']['media'] ?? 0, 'terms' => $state['counts']['terms'] ?? 0 ),
					'uses_acf'   => (bool) array_filter( $this->context->acf ),
					'context'    => $this->context->to_array(),
					'files'      => $state['files'],
				)
			)
		);
		$this->zip->finish();
		$state['done'] = true;
	}

	/** ACF's own export format, for field groups used by this content and ACF-made types. */
	private function acf_definitions( array $definitions ): array {
		$out = array( 'acf' => array(), 'acf_for' => array() );
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_prepare_field_group_for_export' ) ) {
			return $out;
		}
		$types = $this->job->state['options']['post_types'];
		foreach ( acf_get_field_groups() as $group ) {
			$fields = acf_get_fields( $group );
			$for    = array();
			foreach ( $this->field_keys( (array) $fields ) as $key ) {
				$for += array_flip( $this->collector->types_using( "a:$key" ) );
			}
			foreach ( (array) $group['location'] as $rules ) {
				foreach ( (array) $rules as $rule ) {
					if ( 'post_type' === $rule['param'] && '==' === $rule['operator'] && in_array( $rule['value'], $types, true ) ) {
						$for[ $rule['value'] ] = 1;
					}
				}
			}
			if ( $for ) {
				$group['fields']                 = $fields;
				$out['acf']['acf-field-group'][] = acf_prepare_field_group_for_export( $group );
				$out['acf_for'][ $group['key'] ] = array_map( 'strval', array_keys( $for ) );
			}
		}
		if ( function_exists( 'acf_get_internal_post_type_posts' ) ) {
			foreach ( array( 'acf-post-type' => array( 'post_type', $definitions['post_types'] ), 'acf-taxonomy' => array( 'taxonomy', $definitions['taxonomies'] ) ) as $kind => list( $name, $wanted ) ) {
				foreach ( acf_get_internal_post_type_posts( $kind ) as $item ) {
					if ( isset( $wanted[ $item[ $name ] ?? '' ] ) ) {
						$out['acf'][ $kind ][] = acf_prepare_internal_post_type_for_export( $item, $kind );
					}
				}
			}
		}
		return $out;
	}

	private function field_keys( array $fields ): array {
		$keys = array();
		foreach ( $fields as $field ) {
			$keys[] = $field['key'];
			$keys   = array_merge( $keys, $this->field_keys( (array) ( $field['sub_fields'] ?? array() ) ) );
			foreach ( (array) ( $field['layouts'] ?? array() ) as $layout ) {
				$keys = array_merge( $keys, $this->field_keys( (array) ( $layout['sub_fields'] ?? array() ) ) );
			}
		}
		return $keys;
	}
}
