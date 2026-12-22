<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

final class Util {
	/** Marks an imported object as "<source key>:<source id>". */
	public const MARKER = '_wpce_source';
	/** Set while an object is created but not yet filled in. */
	public const PENDING = '_wpce_pending';

	private const SKIP_META = array(
		'_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme', '_wp_trash_meta_status',
		'_wp_trash_meta_time', '_wp_trash_meta_comments_status', '_wp_desired_post_slug',
		'_elementor_css', '_elementor_element_cache', '_elementor_inline_svg', '_elementor_page_assets',
		'_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes',
	);

	/** Meta key flagging a local object that was recognised, not created, by an import. Updates leave it alone. */
	public const ADOPTED = '_wpce_adopted';
	/** Filled by the current import; its slug and parent still need a final check. */
	public const SETTLE = '_wpce_settle';

	/** Keys that never travel, in either direction. MySQL compares meta keys case-insensitively, so this does too. */
	public static function is_skipped_meta( string $key ): bool {
		$key = strtolower( trim( $key ) );
		return in_array( $key, self::SKIP_META, true ) || 0 === strpos( $key, '_wpce_' ) || 0 === strpos( $key, '_oembed_' );
	}

	/** Comment types visitors can see. Editor notes, order notes and the like stay private. */
	public static function comment_types(): array {
		return (array) apply_filters( 'wpce_comment_types', array( '', 'comment', 'pingback', 'trackback', 'review' ) );
	}

	/** May the current user store any HTML? WP-CLI may; site admins on multisite may not. */
	public static function trusted(): bool {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'unfiltered_html' );
	}

	/** wp_kses_post() for meta, looking inside arrays, objects and JSON strings. */
	public static function kses( $value ) {
		if ( is_string( $value ) ) {
			if ( false === strpos( $value, '<' ) && false === stripos( $value, '\\u003c' ) ) {
				return $value;
			}
			$data = '' !== $value && ( '{' === $value[0] || '[' === $value[0] ) ? json_decode( $value ) : null;
			return is_array( $data ) || is_object( $data ) ? Rewriter::encode_like( self::kses( $data ), $value ) : wp_kses_post( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'kses' ), $value );
		}
		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $k => $v ) {
				$value->$k = self::kses( $v );
			}
		}
		return $value;
	}

	/** Raw rows as [ key, raw value ], in order. @param string $type post|term|comment. */
	public static function raw_meta( string $type, int $id ): array {
		global $wpdb;
		$table = $wpdb->{$type . 'meta'};
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE {$type}_id = %d ORDER BY meta_id", $id ), ARRAY_N );
		return array_values(
			array_filter(
				$rows,
				static fn( $r ) => ! self::is_skipped_meta( (string) $r[0] )
			)
		);
	}

	/**
	 * Unserialize a raw meta value. Only stdClass objects are allowed: anything else
	 * in an uploaded package could be an object-injection payload.
	 */
	public static function decode( ?string $raw, &$ok ) {
		$ok = true;
		if ( null === $raw ) {
			return '';
		}
		if ( ! is_serialized( $raw ) ) {
			return $raw;
		}
		$value = @unserialize( trim( $raw ), array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore
		if ( ( false === $value && 'b:0;' !== trim( $raw ) ) || self::has_foreign_object( $value ) ) {
			$ok = false;
		}
		return $value;
	}

	private static function has_foreign_object( $value ): bool {
		if ( is_object( $value ) && ! $value instanceof \stdClass ) {
			return true;
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $child ) {
				if ( self::has_foreign_object( $child ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** wp_slash() skips objects but wp_unslash() does not, which corrupts Beaver Builder data. */
	public static function slash( $value ) {
		return map_deep( $value, static fn( $v ) => is_string( $v ) ? addslashes( $v ) : $v );
	}

	/** JSON that survives invalid UTF-8 in old databases. */
	public static function json( $data ): string {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			$data = map_deep(
				$data,
				static fn( $v ) => is_string( $v ) && ! preg_match( '//u', $v ) ? array( '__b64' => base64_encode( $v ) ) : $v
			);
			$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		if ( false === $json ) {
			throw new \RuntimeException( 'Could not encode data: ' . json_last_error_msg() );
		}
		return $json;
	}

	public static function unjson( string $json ): array {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'Invalid JSON: ' . json_last_error_msg() );
		}
		return false === strpos( $json, '"__b64"' ) ? $data : self::unb64( $data );
	}

	private static function unb64( array $data ): array {
		foreach ( $data as $k => $v ) {
			if ( is_array( $v ) ) {
				$data[ $k ] = array( '__b64' ) === array_keys( $v ) ? (string) base64_decode( (string) $v['__b64'] ) : self::unb64( $v );
			}
		}
		return $data;
	}

	public static function no_scheme( string $url ): string {
		return strtolower( untrailingslashit( (string) preg_replace( '~^(?:https?:)?//~i', '', $url ) ) );
	}

	/** Relative path => attachment ID for the whole media library. */
	public static function attached_files(): array {
		static $files = null;
		if ( null === $files ) {
			global $wpdb;
			$files = array();
			foreach ( $wpdb->get_results( "SELECT m.meta_value, m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment' WHERE m.meta_key = '_wp_attached_file' ORDER BY m.post_id DESC", ARRAY_N ) as $row ) {
				$files[ $row[0] ] = (int) $row[1];
			}
		}
		return $files;
	}

	/** The file as uploaded: skips WordPress's downscaled copy, but keeps deliberate edits and crops. */
	public static function original_file( int $id ): string {
		$file = (string) get_attached_file( $id );
		if ( preg_match( '/-(?:scaled|rotated)\.\w+$/', $file ) ) {
			$original = wp_get_original_image_path( $id );
			if ( $original && is_file( $original ) ) {
				return $original;
			}
		}
		return $file;
	}
}
