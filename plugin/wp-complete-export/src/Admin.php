<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

final class Admin {
	private const PAGE  = 'wp-complete-export';
	private const NONCE = 'wpce';
	private const CAP   = 'manage_options';

	public function hooks(): void {
		add_action(
			'admin_menu',
			fn() => add_management_page( 'Complete Export', 'Complete Export', self::CAP, self::PAGE, array( $this, 'page' ) )
		);
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FILE ), fn( $links ) => array_merge( array( '<a href="' . esc_url( self::url() ) . '">Export / Import</a>' ), $links ) );
		foreach ( array( 'export_start', 'upload', 'import_start', 'step', 'delete' ) as $action ) {
			add_action( "wp_ajax_wpce_$action", fn() => $this->ajax( $action ) );
		}
		add_action( 'admin_post_wpce_download', array( $this, 'download' ) );
		add_action( 'admin_post_wpce_settings', array( $this, 'save_settings' ) );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'tools.php' ) );
	}

	public function assets( string $hook ): void {
		if ( 'tools_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wpce', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
		wp_enqueue_script( 'wpce', plugins_url( 'assets/admin.js', FILE ), array(), VERSION, true );
		wp_localize_script(
			'wpce',
			'wpce',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( self::NONCE ),
				'chunk' => (int) max( 256 * KB_IN_BYTES, min( 960 * KB_IN_BYTES, wp_max_upload_size() * 0.9 - 64 * KB_IN_BYTES ) ),
				'page'  => self::url(),
			)
		);
	}

	/* --------------------------------------------------------------- ajax */

	private function ajax( string $action ): void {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'You are not allowed to do this.', 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		ob_start(); // Notices from other plugins must not corrupt the JSON.
		try {
			$result = $this->{"ajax_$action"}();
			ob_end_clean();
			wp_send_json_success( $result );
		} catch ( \Throwable $e ) {
			ob_end_clean();
			wp_send_json_error( $e->getMessage() );
		}
	}

	private static function text( string $key, string $fallback = '' ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $fallback; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/** @return string[] */
	private static function types(): array {
		return array_map( 'sanitize_text_field', array_filter( (array) wp_unslash( $_POST['post_types'] ?? array() ), 'is_string' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	private function ajax_export_start(): array {
		$job = Exporter::start(
			array(
				'post_types'   => self::types(),
				'media'        => 'url' === self::text( 'media' ) ? 'url' : 'zip',
				'status'       => 'publish' === self::text( 'status' ) ? 'publish' : 'all',
				'comments'     => (bool) self::text( 'comments' ),
				'unused_media' => (bool) self::text( 'unused_media' ),
			)
		);
		return array( 'job' => $job->id );
	}

	/** Receives the zip in pieces, so upload_max_filesize does not matter. */
	private function ajax_upload(): array {
		$id     = self::text( 'job' );
		$offset = (int) self::text( 'offset', '0' );
		$chunk  = $_FILES['chunk'] ?? null; // phpcs:ignore
		if ( ! $chunk || UPLOAD_ERR_OK !== $chunk['error'] || ! is_uploaded_file( $chunk['tmp_name'] ) ) {
			throw new \RuntimeException( 'The upload was interrupted (error ' . (int) ( $chunk['error'] ?? 4 ) . ').' );
		}
		$job  = $id ? Job::load( $id, 'import' ) : Job::create( 'import' );
		$path = $job->dir() . '/package.zip';
		if ( $job->state['phase'] ) {
			throw new \RuntimeException( 'This import has already started.' );
		}
		$out = fopen( $path, 'c+b' );
		if ( ! $out || fstat( $out )['size'] < $offset || ! ftruncate( $out, $offset ) || 0 !== fseek( $out, $offset ) ) {
			throw new \RuntimeException( 'The upload lost its place. Try again.' );
		}
		$in     = fopen( $chunk['tmp_name'], 'rb' );
		$copied = stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );
		if ( $copied !== $chunk['size'] ) {
			throw new \RuntimeException( 'Could not save the upload. Is the disk full?' );
		}
		if ( self::text( 'last' ) ) {
			new Package( $path ); // Throws when it is not one of ours. Cleanup removes the file later.
			$job->state['filename'] = sanitize_file_name( self::text( 'name' ) );
			$job->save();
		}
		return array( 'job' => $job->id );
	}

	private function ajax_import_start(): array {
		$job = Job::load( self::text( 'job' ), 'import' );
		if ( $job->state['phase'] ) {
			throw new \RuntimeException( 'This import has already started.' );
		}
		if ( ! self::types() ) {
			throw new \RuntimeException( 'Choose at least one post type.' );
		}
		$author = (int) self::text( 'author' );
		Importer::begin(
			$job,
			array(
				'existing'   => 'update' === self::text( 'existing' ) ? 'update' : 'skip',
				'status'     => 'draft' === self::text( 'status' ) ? 'draft' : 'keep',
				'author'     => get_userdata( $author ) ? $author : get_current_user_id(),
				'post_types' => self::types(),
				'links'      => (bool) self::text( 'links' ),
				'comments'   => (bool) self::text( 'comments' ),
				'register'   => (bool) self::text( 'register' ),
				'acf'        => (bool) self::text( 'acf' ),
			)
		);
		return array( 'job' => $job->id );
	}

	private function ajax_step(): array {
		$job = Job::load( self::text( 'job' ) );
		if ( ! $job->lock() ) {
			return array( 'busy' => true ) + $this->progress( $job );
		}
		if ( 'import' === $job->state['type'] && ! $job->state['phase'] ) {
			throw new \RuntimeException( 'This import has not been started.' );
		}
		if ( $job->state['done'] ) {
			return array( 'done' => true ) + $this->progress( $job ) + array( 'report' => $this->report( $job ) );
		}
		$limit   = (int) ini_get( 'max_execution_time' );
		$seconds = $limit > 0 ? min( 10, $limit / 3 ) : 10;
		$done    = 'export' === $job->state['type'] ? ( new Exporter( $job ) )->run( $seconds ) : ( new Importer( $job ) )->run( $seconds );
		$out     = array( 'done' => $done ) + $this->progress( $job );
		if ( $done ) {
			$out['report'] = $this->report( $job );
		}
		return $out;
	}

	private function ajax_delete(): array {
		Job::load( self::text( 'job' ) )->delete();
		return array();
	}

	private function progress( Job $job ): array {
		$s     = $job->state;
		$c     = $s['counts'];
		$phase = $s['phase'];
		if ( 'export' === $s['type'] ) {
			$media  = $s['media_total'];
			$file   = 'files' === $phase ? $s['cursor'] : 0;
			$steps  = array(
				'posts'      => array( 0, 40, ( $c['posts'] ?? 0 ) / max( 1, $s['total'] ), sprintf( 'Reading posts: %d of %d', $c['posts'] ?? 0, $s['total'] ) ),
				'references' => array( 40, 55, ( $s['done_media'] ?? 0 ) / max( 1, $media ), 'Collecting images and terms' ),
				'files'      => array( 55, 99, $file / max( 1, $media ), sprintf( 'Adding files: %d of %d', $file, $media ) ),
				'finish'     => array( 99, 100, 0, 'Finishing' ),
			);
		} else {
			$media = ( $c['media'] ?? 0 ) + ( $c['media_existing'] ?? 0 );
			$posts = ( $c['created'] ?? 0 ) + ( $c['updated'] ?? 0 ) + ( $c['skipped'] ?? 0 );
			$steps = array(
				'prepare'      => array( 0, 1, 0, 'Preparing' ),
				'terms'        => array( 1, 5, 0, 'Creating terms' ),
				'media'        => array( 5, 60, $media / max( 1, $s['total_media'] ), sprintf( 'Importing media: %d of %d', $media, $s['total_media'] ) ),
				'create_posts' => array( 60, 65, 0, 'Creating posts' ),
				'fill_posts'   => array( 65, 95, $posts / max( 1, $s['total_posts'] ), sprintf( 'Filling in posts: %d of %d', $posts, $s['total_posts'] ) ),
				'settle_posts' => array( 95, 96, 0, 'Checking addresses' ),
				'fill_terms'   => array( 96, 97, 0, 'Filling in terms' ),
				'settle_terms' => array( 97, 97, 0, 'Filling in terms' ),
				'fill_media'   => array( 97, 99, 0, 'Linking media' ),
				'finish'       => array( 99, 100, 0, 'Finishing' ),
			);
		}
		list( $from, $to, $part, $text ) = $steps[ $phase ] ?? array( 0, 0, 0, 'Starting' );
		return array(
			'percent' => $s['done'] ? 100 : (int) ( $from + ( $to - $from ) * min( 1, $part ) ),
			'text'    => $s['done'] ? 'Done' : $text,
		);
	}

	private function report( Job $job ): string {
		$labels = 'export' === $job->state['type']
			? array( 'posts' => 'posts', 'terms' => 'terms', 'media' => 'media items', 'files' => 'files in the zip', 'failed' => 'items left out' )
			: array( 'created' => 'posts created', 'updated' => 'posts updated', 'skipped' => 'posts skipped (already here)', 'media' => 'media files imported', 'media_existing' => 'media files reused', 'terms' => 'terms created', 'terms_existing' => 'terms reused', 'comments' => 'comments', 'acf' => 'ACF definitions', 'failed' => 'items failed' );
		$failed = (int) ( $job->state['counts']['failed'] ?? 0 );
		$title  = 'export' === $job->state['type'] ? 'Export finished' : 'Import finished';
		$html   = '<h2 tabindex="-1">' . esc_html( $failed ? "$title with " . number_format_i18n( $failed ) . ( 1 === $failed ? ' problem' : ' problems' ) : $title ) . '</h2>';
		if ( $failed ) {
			$html .= '<div class="notice notice-error inline"><p>Some items could not be processed. They are marked ERROR below.</p></div>';
		}
		$html  .= '<ul class="wpce-counts">';
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $job->state['counts'][ $key ] ) ) {
				if ( 1 === $job->state['counts'][ $key ] ) {
					$label = preg_replace( '/^(\w+?)s\b|\b(item|file)s\b/', '$1$2', $label );
				}
				$html .= '<li><strong>' . esc_html( number_format_i18n( $job->state['counts'][ $key ] ) ) . '</strong> ' . esc_html( $label ) . '</li>';
			}
		}
		$html .= '</ul>';
		$max   = 500;
		$lines = $job->log_lines( $max + 1 );
		if ( $lines ) {
			$more  = count( $lines ) > $max;
			$lines = array_slice( $lines, 0, $max );
			usort( $lines, static fn( $a, $b ) => ( 0 === strpos( $b, 'ERROR' ) ) <=> ( 0 === strpos( $a, 'ERROR' ) ) );
			$html .= '<details open><summary>' . esc_html( $more ? "Things to check (first $max shown)" : sprintf( 'Things to check (%d)', count( $lines ) ) ) . '</summary><div class="wpce-log" tabindex="0" role="region" aria-label="Things to check"><ul>';
			foreach ( $lines as $line ) {
				$html .= '<li>' . esc_html( $line ) . '</li>';
			}
			$html .= '</ul></div></details>';
		}
		if ( 'export' === $job->state['type'] ) {
			$html .= '<p><a class="button button-primary" href="' . esc_url( self::download_url( $job ) ) . '">Download ' . esc_html( size_format( (int) filesize( $job->dir() . '/package.zip' ), 1 ) ) . ' zip</a> <a class="button" href="' . esc_url( self::url() ) . '">Create another export</a></p>';
		}
		return $html;
	}

	private static function download_url( Job $job ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=wpce_download&job=' . $job->id ), self::NONCE );
	}

	public function download(): void {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You are not allowed to do this.', 403 );
		}
		try {
			$job = Job::load( sanitize_text_field( wp_unslash( $_GET['job'] ?? '' ) ), 'export' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ), 404 );
		}
		$file = $job->dir() . '/package.zip';
		if ( ! $job->state['done'] || ! is_file( $file ) ) {
			wp_die( 'This export is not finished.', 404 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $job->state['filename'] . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore
		exit;
	}

	public function save_settings(): void {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You are not allowed to do this.', 403 );
		}
		update_option( 'wpce_meta_keys', sanitize_textarea_field( wp_unslash( $_POST['meta_keys'] ?? '' ) ) );
		$saved = (array) get_option( 'wpce_registered', array() );
		foreach ( array_filter( (array) wp_unslash( $_POST['forget'] ?? array() ), 'is_string' ) as $item ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			list( $kind, $name ) = explode( ':', $item, 2 ) + array( 1 => '' );
			if ( isset( $saved[ $kind ][ $name ] ) ) {
				unset( $saved[ $kind ][ $name ] );
			}
		}
		update_option( 'wpce_registered', array_filter( $saved ) );
		delete_option( 'rewrite_rules' );
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'saved' => 1 ) ) );
		exit;
	}

	/* -------------------------------------------------------------- pages */

	public function page(): void {
		$tabs = array( 'export' => 'Export', 'import' => 'Import', 'settings' => 'Settings' );
		$tab  = sanitize_key( $_GET['tab'] ?? 'export' ); // phpcs:ignore WordPress.Security.NonceVerification
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'export';
		echo '<div class="wrap wpce"><h1>Complete Export</h1><nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a class="nav-tab%s" href="%s"%s>%s</a>', $key === $tab ? ' nav-tab-active' : '', esc_url( self::url( array( 'tab' => $key ) ) ), $key === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';
		$this->{"tab_$tab"}();
		?>
		<div class="wpce-progress" tabindex="-1" hidden>
			<progress max="100" value="0" aria-labelledby="wpce-text"></progress>
			<p id="wpce-text"></p>
			<p class="description">Keep this tab open until it finishes. If it closes, come back to this address to continue.</p>
		</div>
		<p id="wpce-status" class="screen-reader-text" role="status"></p>
		<div class="wpce-result" role="region" aria-label="Result"></div>
		</div>
		<?php
	}

	private function types_table( array $types, array $notes = array() ): void {
		echo '<fieldset><legend>Post types</legend><p><label><input type="checkbox" class="wpce-all"> <strong>Select all</strong></label><span class="wpce-all-note"></span></p><ul class="wpce-types">';
		foreach ( $types as $name => $info ) {
			printf(
				'<li><label><input type="checkbox" name="post_types[]" value="%1$s"%5$s> %2$s <span class="count">(%3$s)</span> <code>%1$s</code>%4$s</label></li>',
				esc_attr( (string) $name ),
				esc_html( $info['label'] ),
				esc_html( number_format_i18n( $info['count'] ) ),
				isset( $notes[ $name ] ) ? ' <em>' . esc_html( $notes[ $name ] ) . '</em>' : '',
				( ! empty( $info['checked'] ) ? ' checked' : '' ) . ( ! empty( $info['sensitive'] ) ? ' data-sensitive' : '' )
			);
		}
		echo '</ul></fieldset>';
	}

	private function tab_export(): void {
		if ( $this->resume( 'export' ) ) {
			return;
		}
		$available = Types::available();
		$sensitive = array_keys( array_filter( $available, static fn( $t ) => $t['sensitive'] ) );
		?>
		<form class="wpce-form" data-action="export_start">
			<?php $this->types_table( $available, array_fill_keys( $sensitive, 'not public, may hold private records such as form entries or orders' ) ); ?>
			<fieldset>
				<legend>Images and files</legend>
				<label><input type="radio" name="media" value="zip" checked> Include them in the zip. <span class="description">Works even if this site is offline or private when you import.</span></label>
				<label><input type="radio" name="media" value="url"> Link to them. <span class="description">Small file, but this site must be publicly reachable during the import.</span></label>
				<label><input type="checkbox" name="unused_media" value="1"> Also include media library files these posts don't use</label>
			</fieldset>
			<fieldset>
				<legend>Options</legend>
				<label>Status <select name="status"><option value="all">All, including drafts and private</option><option value="publish">Published only, without password-protected</option></select></label>
				<label><input type="checkbox" name="comments" value="1" checked> Include comments</label>
			</fieldset>
			<p class="description">The zip leaves out the email addresses of accounts and commenters, IP addresses and unapproved comments. It does include author slugs, as seen in author page URLs. To share it publicly, choose "Published only", and check that your posts and custom fields hold nothing private.</p>
			<?php submit_button( 'Create export' ); ?>
		</form>
		<?php
		$jobs = Job::all( 'export' );
		if ( $jobs ) {
			echo '<h2 id="wpce-recent" tabindex="-1">Recent exports</h2><p class="description">Deleted automatically about a day after they were last used.</p><ul class="wpce-recent">';
			foreach ( $jobs as $job ) {
				$name = $job->state['filename'];
				printf(
					'<li><a href="%1$s">%2$s</a> %3$s <button type="button" class="button-link button-link-delete" data-delete="%4$s" data-name="%2$s" aria-label="Delete %2$s">Delete</button></li>',
					esc_url( $job->state['done'] ? self::download_url( $job ) : self::url( array( 'job' => $job->id ) ) ),
					esc_attr( $name ),
					$job->state['done'] ? '(<a href="' . esc_url( self::url( array( 'job' => $job->id ) ) ) . '">report<span class="screen-reader-text"> for ' . esc_html( $name ) . '</span></a>)' : '(unfinished, open to continue)',
					esc_attr( $job->id )
				);
			}
			echo '</ul>';
		}
	}

	/** When the address names a job that has started, show its progress or report instead of a form. */
	private function resume( string $type ): bool {
		$id = sanitize_text_field( wp_unslash( $_GET['job'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $id ) {
			return false;
		}
		try {
			$job = Job::load( $id, $type );
			if ( ! $job->state['phase'] ) {
				return false;
			}
			printf( '<div data-resume="%s"></div>', esc_attr( $id ) );
		} catch ( \Throwable $e ) {
			printf( '<div class="notice notice-error"><p>%s</p></div><p><a href="%s">Start again</a></p>', esc_html( $e->getMessage() ), esc_url( self::url( array( 'tab' => $type ) ) ) );
		}
		return true;
	}

	private function tab_import(): void {
		if ( $this->resume( 'import' ) ) {
			return;
		}
		$id = sanitize_text_field( wp_unslash( $_GET['job'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $id ) {
			?>
			<form class="wpce-upload">
				<fieldset>
					<legend>Choose an export</legend>
					<label for="wpce-file">Zip made by this plugin on the other site</label>
					<input type="file" id="wpce-file" accept=".zip" required>
				</fieldset>
				<p class="description">Nothing is imported until you confirm on the next screen. Back up the database first.</p>
				<?php submit_button( 'Upload and review' ); ?>
			</form>
			<?php
			return;
		}
		try {
			$job     = Job::load( $id, 'import' );
			$package = new Package( Importer::path( $job ) );
			$this->import_form( $job, $package->manifest(), $package->json( 'data/definitions.json' ) );
		} catch ( \Throwable $e ) {
			printf( '<div class="notice notice-error"><p>%s</p></div><p><a href="%s">Choose another file</a></p>', esc_html( $e->getMessage() ), esc_url( self::url( array( 'tab' => 'import' ) ) ) );
		}
	}

	private function import_form( Job $job, array $manifest, array $definitions ): void {
		$missing = Types::missing( $definitions );
		$types   = array();
		foreach ( $manifest['types'] as $name => $info ) {
			$types[ $name ] = $info + array( 'checked' => true );
		}
		printf(
			'<p>From <strong>%s</strong> (%s), with %s media items.</p>',
			esc_html( $manifest['name'] ),
			esc_html( (string) wp_parse_url( $manifest['source']['homes'][0], PHP_URL_HOST ) ),
			esc_html( number_format_i18n( $manifest['counts']['media'] ) )
		);
		if ( $manifest['uses_acf'] && ! function_exists( 'acf_get_field' ) ) {
			echo '<div class="notice notice-warning inline"><p>This content uses ACF fields, but ACF is not active here. Values will import correctly and appear once you activate it. To bring the field groups too, activate ACF before importing.</p></div>';
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			echo '<div class="notice notice-warning inline"><p>Your account may not post unfiltered HTML, so iframes, forms and scripts will be removed from the imported content. A network administrator can import it intact.</p></div>';
		}
		if ( 'url' === $manifest['media_mode'] ) {
			printf( '<p>Files will be downloaded from: <strong>%s</strong>. Only continue if you recognise these.</p>', esc_html( implode( ', ', $manifest['hosts'] ) ) );
		}
		$notes = array();
		foreach ( $missing['post_types'] as $name ) {
			$notes[ $name ] = 'not registered on this site' . ( empty( $definitions['post_types'][ $name ]['restricted'] ) ? '' : '; had special permissions, so only administrators will manage it here' );
		}
		?>
		<form class="wpce-form" data-action="import_start">
			<input type="hidden" name="job" value="<?php echo esc_attr( $job->id ); ?>">
			<?php $this->types_table( $types, $notes ); ?>
			<fieldset>
				<legend>Posts that are already here</legend>
				<label><input type="radio" name="existing" value="skip" checked> Skip them</label>
				<label><input type="radio" name="existing" value="update"> Update them. <span class="description">Overwrites edits made here, also in matching posts if one site is a copy of the other. Terms, media and ACF field groups this site had of its own are left alone.</span></label>
			</fieldset>
			<fieldset>
				<legend>Options</legend>
				<label>Status <select name="status"><option value="keep">Keep each post's status</option><option value="draft">Import everything as drafts</option></select></label>
				<label>If no user here has the same author slug, assign to
					<?php
					wp_dropdown_users(
						array(
							'name'       => 'author',
							'selected'   => get_current_user_id(),
							'capability' => array( 'edit_posts' ),
						)
					);
					?>
				</label>
				<label><input type="checkbox" name="links" value="1" checked> Point links to the old site at this one</label>
				<label><input type="checkbox" name="comments" value="1" checked> Import comments</label>
				<label><input type="checkbox" name="register" value="1" checked> Register post types and taxonomies this site lacks <span class="description">(this plugin must stay active to keep them, unless your theme or another plugin adds them)</span></label>
				<?php if ( $missing['taxonomies'] ) : ?>
					<p class="description">Taxonomies this site lacks: <?php echo esc_html( implode( ', ', $missing['taxonomies'] ) ); ?>. Without the option above, their terms are skipped.</p>
				<?php endif; ?>
				<label><input type="checkbox" name="acf" value="1" checked> Import ACF field groups this site lacks</label>
			</fieldset>
			<?php submit_button( 'Import' ); ?>
		</form>
		<?php
	}

	private function tab_settings(): void {
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
		}
		$bad = FieldRules::parse( (string) get_option( 'wpce_meta_keys', '' ) )[1];
		if ( $bad ) {
			printf( '<div class="notice notice-warning"><p>These lines were not understood and are ignored: <code>%s</code></p></div>', esc_html( implode( ' | ', $bad ) ) );
		}
		$saved = (array) get_option( 'wpce_registered', array() );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpce_settings">
			<?php wp_nonce_field( self::NONCE ); ?>
			<fieldset>
				<legend>Extra meta keys that hold IDs</legend>
				<p>ACF, Meta Box, Pods, Carbon Fields, WooCommerce, Yoast and Rank Math are recognised automatically, as are keys with names like <code>hero_image</code> or <code>gallery_ids</code>. List anything else here on the <strong>exporting</strong> site, one per line.</p>
				<textarea name="meta_keys" rows="6" class="code" aria-label="Meta keys" aria-describedby="wpce-keys-help" placeholder="custom_key = image&#10;linked_item = post&#10;slide_*_id = image&#10;photo_number = ignore"><?php echo esc_textarea( (string) get_option( 'wpce_meta_keys', '' ) ); ?></textarea>
				<p class="description" id="wpce-keys-help">Write <code>key = type</code>, for example <code>custom_key = image</code>. Types: image, post, term, user, ignore. <code>*</code> matches anything.</p>
			</fieldset>
			<?php if ( array_filter( $saved ) ) : ?>
				<fieldset>
					<legend>Post types and taxonomies kept registered by this plugin</legend>
					<p>Tick any to stop registering. Their content stays in the database.</p>
					<?php
					foreach ( $saved as $kind => $items ) {
						foreach ( array_keys( (array) $items ) as $name ) {
							printf( '<label><input type="checkbox" name="forget[]" value="%1$s"> %3$s: <code>%2$s</code></label>', esc_attr( "$kind:$name" ), esc_html( (string) $name ), 'post_types' === $kind ? 'Post type' : 'Taxonomy' );
						}
					}
					?>
				</fieldset>
			<?php endif; ?>
			<?php submit_button( 'Save settings' ); ?>
		</form>
		<?php
	}
}
