<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/**
 * Finds every ID and URL reference inside post content and meta, and passes each
 * one to a RefMapper exactly once. Pure PHP: no WordPress calls.
 *
 * Export and import both run this class, so anything export collects, import remaps.
 */
final class Rewriter {
	/** Attributes of core blocks that hold IDs. */
	private const BLOCK_ATTRS = array(
		'image'               => array( 'id' => 'attachment' ),
		'cover'               => array( 'id' => 'attachment' ),
		'audio'               => array( 'id' => 'attachment' ),
		'video'               => array( 'id' => 'attachment' ),
		'file'                => array( 'id' => 'attachment' ),
		'media-text'          => array( 'mediaId' => 'attachment' ),
		'gallery'             => array( 'ids' => 'attachment' ),
		'block'               => array( 'ref' => 'post' ),
		'navigation'          => array( 'ref' => 'post' ),
		'page-list'           => array( 'parentPageID' => 'post' ),
		'latest-posts'        => array( 'selectedAuthor' => 'user' ),
		'avatar'              => array( 'userId' => 'user' ),
	);

	private const ACF_TYPES = array(
		'image'                    => 'attachment',
		'file'                     => 'attachment',
		'gallery'                  => 'attachment',
		'image_aspect_ratio_crop'  => 'attachment',
		'image_crop'               => 'attachment',
		'post_object'              => 'post',
		'relationship'             => 'post',
		'page_link'                => 'post',
		'taxonomy'                 => 'term',
		'user'                     => 'user',
	);

	/** Shortcode attributes that hold IDs but do not have media-like names. */
	private const SHORTCODES = array(
		'gallery'                  => array( 'id' => 'post', 'ids' => 'attachment', 'include' => 'attachment', 'exclude' => 'attachment' ),
		'playlist'                 => array( 'id' => 'post', 'ids' => 'attachment', 'include' => 'attachment', 'exclude' => 'attachment' ),
		'contact-form-7'           => array( 'id' => 'post' ),
		'elementor-template'       => array( 'id' => 'post' ),
		'fl_builder_insert_layout' => array( 'id' => 'post' ),
		'wpforms'                  => array( 'id' => 'post' ),
		'product'                  => array( 'id' => 'post' ),
		'product_page'             => array( 'id' => 'post' ),
		'add_to_cart'              => array( 'id' => 'post' ),
		'add_to_cart_url'          => array( 'id' => 'post' ),
		'products'                 => array( 'ids' => 'post' ),
		'product_categories'       => array( 'ids' => 'term', 'parent' => 'term' ),
		'vc_media_grid'            => array( 'include' => 'attachment' ),
		'vc_masonry_media_grid'    => array( 'include' => 'attachment' ),
		'vc_basic_grid'            => array( 'include' => 'post', 'exclude' => 'post', 'taxonomies' => 'term', 'exclude_filter' => 'term' ),
		'vc_masonry_grid'          => array( 'include' => 'post', 'exclude' => 'post', 'taxonomies' => 'term', 'exclude_filter' => 'term' ),
	);

	/** One or more numbers separated by commas or spaces. */
	private const IDS = '/^[\s,]*\d+(?:[\s,]+\d+)*[\s,]*$/';

	/** Query arguments in links that hold an ID. */
	public const LINK_ARGS = array( 'p' => 'post', 'page_id' => 'post', 'attachment_id' => 'post', 'cat' => 'term', 'author' => 'user' );

	/** Keys that builders use for a saved template's post ID. */
	private const POST_KEYS = array( 'template_id', 'templateID' );

	private const MEDIA_NOUNS = 'image|img|photo|picture|pic|logo|icon|thumbnail|thumb|gallery|banner|avatar|background|bg|attachment|media|poster|video|audio|file|pdf|headshot|portrait|hero';

	private Context $context;
	private RefMapper $mapper;
	/** @var string[] Source uploads bases as host/path, no scheme or trailing slash. */
	private array $uploads;
	/** @var string[] Source site bases as host/path. */
	private array $homes;
	private string $url_regex;
	private string $encoded_regex;
	private string $relative_regex = '';
	private string $relative_base  = '';
	/** Path of the source site when it lives in a subfolder. */
	private string $home_path      = '';

	/** @param array{uploads:string[],homes:string[]} $source */
	public function __construct( array $source, Context $context, RefMapper $mapper ) {
		$this->context = $context;
		$this->mapper  = $mapper;
		$this->uploads = self::bases( (array) $source['uploads'] );
		$this->homes   = self::bases( (array) $source['homes'] );

		$hosts = array();
		foreach ( array_merge( $this->uploads, $this->homes ) as $base ) {
			$hosts[ preg_quote( explode( '/', $base )[0], '~' ) ] = true;
		}
		$hosts = implode( '|', array_keys( $hosts ) );
		// Slashes may be JSON-escaped (\/) when JSON sits inside HTML attributes.
		$this->url_regex     = '~(?:https?:)?(\\\\?/)\1(' . $hosts . ')(?![\w-]|\.\w|:\d)((?:\\\\/|[^\s"\'<>(){}\[\]\\\\,|])*)~i';
		$this->encoded_regex = '~https?%3A%2F%2F(?:' . str_replace( ':', '%3A', $hosts ) . ')(?=%2F|%3F|%23|[^\w.%-]|$)(?:[\w.\~+-]|%[0-9A-F]{2})*~i';

		$slash           = $this->homes ? strpos( $this->homes[ count( $this->homes ) - 1 ], '/' ) : false;
		$this->home_path = false === $slash ? '' : substr( $this->homes[ count( $this->homes ) - 1 ], $slash );
		if ( $this->uploads ) {
			$first = $this->uploads[0];
			$slash = strpos( $first, '/' );
			if ( false !== $slash ) {
				$this->relative_base  = substr( $first, $slash );
				$this->relative_regex = '~(?<=["\'(=,;\s]|^)' . preg_quote( $this->relative_base, '~' ) . '(/[^\s"\'<>()\\\\,|]+)~';
			}
		}
	}

	private static function bases( array $urls ): array {
		$out = array();
		foreach ( $urls as $url ) {
			$out[] = rtrim( (string) preg_replace( '~^(?:https?:)?//~i', '', (string) $url ), '/' );
		}
		$out = array_values( array_unique( array_filter( $out ) ) );
		usort( $out, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
		return $out;
	}

	/* ---------------------------------------------------------------- meta */

	/**
	 * Rewrite all meta of one object. Needs the whole set because ACF stores the
	 * field key of "photo" in a sibling row named "_photo".
	 *
	 * @param string $object post|term|comment, optionally with a type: "post:shop_coupon".
	 * @param array  $pairs  List of [ key, value ].
	 */
	public function meta( string $object, array $pairs ): array {
		$first = array();
		foreach ( $pairs as $pair ) {
			if ( ! isset( $first[ $pair[0] ] ) ) {
				$first[ $pair[0] ] = $pair[1];
			}
		}
		foreach ( $pairs as $i => $pair ) {
			$pairs[ $i ][1] = $this->meta_value( $object, (string) $pair[0], $pair[1], $first );
		}
		return $pairs;
	}

	private function meta_value( string $object, string $key, $value, array $all ) {
		$rule = $this->context->rule( $object, $key );
		if ( null !== $rule ) {
			return $this->ruled( $rule, $value );
		}
		if ( '_menu_item_object_id' === $key ) {
			$kind = $all['_menu_item_type'] ?? '';
			if ( 'post_type' === $kind || 'taxonomy' === $kind ) {
				return $this->typed( 'post_type' === $kind ? 'post' : 'term', $value );
			}
			return $value;
		}
		$ref = $all[ '_' . $key ] ?? null;
		if ( is_string( $ref ) && 0 === strpos( $ref, 'field_' ) ) {
			return $this->acf( $this->context->acf_type( $ref ), $value, $key );
		}
		if ( is_string( $value ) && 0 === strpos( $value, 'field_' ) ) {
			return $value; // An ACF field key.
		}
		if ( false !== strpos( $key, '|' ) ) {
			return $this->carbon( $key, $value, $all );
		}
		return $this->value( $value, $key );
	}

	/** Carbon Fields keys look like _root|child:grandchild|index|n|property. */
	private function carbon( string $key, $value, array $all ) {
		if ( is_string( $value ) && preg_match( '/^(post|term|user):([\w-]+):(\d+)$/', $value, $m ) ) {
			$id = $this->map( $m[1], (int) $m[3], false );
			return $id ? "$m[1]:$m[2]:$id" : '';
		}
		if ( '|id' === substr( $key, -3 ) ) {
			$type = $all[ substr( $key, 0, -2 ) . 'type' ] ?? '';
			if ( in_array( $type, array( 'post', 'term', 'user' ), true ) ) {
				return $this->typed( $type, $value );
			}
		}
		$parts = explode( '|', $key );
		$names = explode( ':', (string) ( $parts[1] ?? '' ) );
		$name  = (string) end( $names );
		return $this->value( $value, '' !== $name ? $name : $parts[0] );
	}

	/** @param string|array $rule Type name, or [ 'fields' => [ key => rule ] ] for nested groups. */
	private function ruled( $rule, $value ) {
		if ( is_string( $rule ) ) {
			return 'ignore' === $rule ? $value : $this->typed( $rule, $value );
		}
		if ( ! is_array( $value ) || empty( $rule['fields'] ) ) {
			return $this->value( $value, '' );
		}
		foreach ( $value as $k => $child ) {
			if ( is_int( $k ) ) {
				$value[ $k ] = $this->ruled( $rule, $child );
			} elseif ( isset( $rule['fields'][ $k ] ) ) {
				$value[ $k ] = $this->ruled( $rule['fields'][ $k ], $child );
			} else {
				$value[ $k ] = $this->value( $child, (string) $k );
			}
		}
		return $value;
	}

	private function acf( string $type, $value, string $key ) {
		if ( isset( self::ACF_TYPES[ $type ] ) ) {
			return $this->typed( self::ACF_TYPES[ $type ], $value );
		}
		if ( 'icon_picker' === $type && is_array( $value ) && 'media_library' === ( $value['type'] ?? '' ) ) {
			$value['value'] = $this->typed( 'attachment', $value['value'] ?? '' );
			return $value;
		}
		// A known non-media type must not be guessed at from its name (a number field called "photo").
		return $this->value( $value, '' === $type ? $key : '' );
	}

	/** Value known to hold one or more IDs of $type, in whichever format the plugin uses. */
	private function typed( string $type, $value ) {
		if ( is_array( $value ) ) {
			if ( isset( $value['id'] ) || isset( $value['ID'] ) ) {
				$k           = isset( $value['id'] ) ? 'id' : 'ID';
				$value[ $k ] = $this->typed( $type, $value[ $k ] );
				$id          = $value[ $k ];
				unset( $value[ $k ] );
				return array( $k => $id ) + $this->walk( $value );
			}
			$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
			$out     = array();
			foreach ( $value as $k => $child ) {
				$new = $this->typed( $type, $child );
				if ( $is_list && self::is_id( $child ) && ! $new ) {
					continue; // Drop references that no longer resolve.
				}
				$out[ $k ] = $new;
			}
			return $is_list ? array_values( $out ) : $out;
		}
		if ( self::is_id( $value ) ) {
			$new = $this->map( $type, (int) $value, false );
			return is_int( $value ) ? $new : ( $new ? (string) $new : '' );
		}
		if ( is_string( $value ) && preg_match( self::IDS, $value ) ) {
			return $this->id_list( $type, $value );
		}
		if ( is_string( $value ) && '' !== $value && ( '[' === $value[0] || '{' === $value[0] ) ) {
			$data = json_decode( $value );
			if ( is_array( $data ) || $data instanceof \stdClass ) {
				$before = json_encode( $data );
				$data   = is_array( $data ) ? $this->typed( $type, $data ) : $this->walk( $data );
				return json_encode( $data ) === $before ? $value : self::encode_like( $data, $value );
			}
		}
		return $this->value( $value, '' );
	}

	/* ------------------------------------------------------------- generic */

	/** Rewrite a value of unknown shape. $key drives the "looks like an image field" guess. */
	public function value( $value, string $key = '' ) {
		if ( is_int( $value ) || is_string( $value ) ) {
			if ( self::is_id( $value ) ) {
				$type = $this->guess_type( $key );
				$new  = $type ? $this->soft( $type, (int) $value ) : null;
				return null === $new ? $value : ( is_int( $value ) ? $new : ( $new ? (string) $new : '' ) );
			}
			if ( is_int( $value ) || '' === $value ) {
				return $value;
			}
			if ( preg_match( self::IDS, $value ) ) {
				$type = $this->guess_type( $key );
				return $type ? $this->soft_list( $type, $value ) : $value;
			}
			if ( '{' === $value[0] || '[' === $value[0] ) {
				$json = $this->json( $value, $key );
				if ( null !== $json ) {
					return $json;
				}
			}
			return $this->content( $value );
		}
		if ( is_array( $value ) && $value && $this->guess_type( $key ) && self::all_ids( $value ) ) {
			$type = $this->guess_type( $key );
			foreach ( $value as $k => $id ) {
				$new = $this->soft( $type, (int) $id );
				if ( null !== $new ) {
					$value[ $k ] = is_int( $id ) ? $new : (string) $new;
				}
			}
			return $value;
		}
		if ( is_array( $value ) || $value instanceof \stdClass ) {
			return $this->walk( $value );
		}
		return $value;
	}

	/** JSON kept in a string (Elementor, Breakdance...). Null when it is not JSON. */
	private function json( string $string, string $key = '' ): ?string {
		$data = json_decode( $string );
		if ( ! is_array( $data ) && ! $data instanceof \stdClass ) {
			return null;
		}
		$before = json_encode( $data );
		$data   = $this->value( $data, $key );
		if ( json_encode( $data ) === $before ) {
			return $string;
		}
		return self::encode_like( $data, $string );
	}

	/** Encode with the same escaping style as the original JSON. */
	public static function encode_like( $data, string $string ): string {
		$flags = 0;
		if ( false === strpos( $string, '\\/' ) ) {
			$flags |= JSON_UNESCAPED_SLASHES;
		}
		if ( ! preg_match( '/\\\\u[0-9a-f]{4}/i', $string ) ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}
		$out = json_encode( $data, $flags );
		return false === $out ? $string : $out;
	}

	/**
	 * Walk an array or stdClass, keeping its shape.
	 *
	 * @param array|\stdClass $node
	 * @param string[]        $skip Keys already handled by the caller.
	 */
	private function walk( $node, array $skip = array() ) {
		$children = is_array( $node ) ? $node : get_object_vars( $node );
		$media    = $this->is_media_object( $children );
		foreach ( $children as $k => $child ) {
			$key = (string) $k;
			if ( in_array( $key, $skip, true ) ) {
				continue;
			}
			$ref = $children[ '_' . $key ] ?? null;
			if ( ( 'id' === $key || 'ID' === $key ) && $media ) {
				$new = $this->soft( 'attachment', (int) $child );
				$new = null === $new ? $child : ( is_int( $child ) ? $new : (string) $new );
			} elseif ( is_string( $ref ) && 0 === strpos( $ref, 'field_' ) ) {
				$new = $this->acf( $this->context->acf_type( $ref ), $child, $key );
			} elseif ( 0 === strpos( $key, 'field_' ) ) {
				$new = $this->acf( $this->context->acf_type( $key ), $child, '' );
			} else {
				$new = $this->value( $child, $key );
			}
			if ( is_array( $node ) ) {
				$node[ $k ] = $new;
			} else {
				$node->{$k} = $new;
			}
		}
		return $node;
	}

	/** { id: 12, url: ".../uploads/..." } is how nearly every builder stores an image. */
	private function is_media_object( array $children ): bool {
		$id = $children['id'] ?? $children['ID'] ?? null;
		if ( ! self::is_id( $id ) ) {
			return false;
		}
		foreach ( array( 'url', 'src', 'full', 'link', 'fullUrl', 'thumbnail' ) as $k ) {
			if ( isset( $children[ $k ] ) && is_string( $children[ $k ] ) && $this->is_upload( $children[ $k ] ) ) {
				return true;
			}
		}
		return false;
	}

	private function is_upload( string $url ): bool {
		foreach ( $this->uploads as $base ) {
			if ( false !== stripos( $url, $base . '/' ) ) {
				return true;
			}
		}
		return $this->relative_base && 0 === strpos( $url, $this->relative_base . '/' );
	}

	private function guess_type( string $key ): ?string {
		if ( in_array( $key, self::POST_KEYS, true ) ) {
			return 'post';
		}
		return self::looks_like_media( $key ) ? 'attachment' : null;
	}

	public static function looks_like_media( string $key ): bool {
		if ( '' === $key ) {
			return false;
		}
		$key = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key );
		$key = trim( strtolower( str_replace( '-', '_', (string) $key ) ), '_' );
		if ( preg_match( '/^(?:show|hide|enable|disable|has|is|use|no|num|number|count|total|max|min|with|display|lazy|allow)_/', $key ) ) {
			return false;
		}
		return (bool) preg_match(
			'/(?:^|_)(?:' . self::MEDIA_NOUNS . ')s?(?:_(?:desktop|mobile|tablet|left|right|top|bottom|large|medium|small|hover|retina|dark|light|\d+))*(?:_ids?)?$/',
			$key
		);
	}

	private static function is_id( $value ): bool {
		return ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && preg_match( '/^[1-9]\d{0,17}$/', $value ) );
	}

	private static function all_ids( array $values ): bool {
		foreach ( $values as $v ) {
			if ( ! self::is_id( $v ) ) {
				return false;
			}
		}
		return true;
	}

	private function map( string $type, int $id, bool $soft ): int {
		$new = $this->mapper->id( $type, $id, $soft );
		return null === $new ? $id : $new;
	}

	/** Inferred reference. An ID of 1 is far more likely to be a boolean. */
	private function soft( string $type, int $id ): ?int {
		return $id > 1 ? $this->mapper->id( $type, $id, true ) : null;
	}

	/** Definite list of IDs in a string. Unresolved ones are dropped. */
	private function id_list( string $type, string $list ): string {
		$ids = array();
		foreach ( preg_split( '/[\s,]+/', $list, -1, PREG_SPLIT_NO_EMPTY ) as $id ) {
			$ids[] = (int) $id ? $this->map( $type, (int) $id, false ) : 0;
		}
		return implode( ',', array_filter( $ids ) );
	}

	private function soft_list( string $type, string $csv ): string {
		return (string) preg_replace_callback(
			'/\d+/',
			function ( $m ) use ( $type ) {
				$new = $this->soft( $type, (int) $m[0] );
				return (string) ( null === $new ? $m[0] : $new );
			},
			$csv
		);
	}

	/* ------------------------------------------------------------- content */

	/** Rewrite a string that may contain blocks, shortcodes, HTML and URLs. */
	public function content( string $text ): string {
		if ( false === strpos( $text, '<!-- wp:' ) ) {
			return $this->text( $text );
		}
		// Same tokenizer as WP_Block_Parser. Only changed delimiters are re-encoded, so
		// everything else stays byte-identical (parse + serialize would not).
		$found = preg_match_all(
			'/<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+({(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?\/?-->/s',
			$text,
			$tokens,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE
		);
		if ( false === $found ) {
			return $this->text( $text );
		}
		$out = '';
		$pos = 0;
		foreach ( $tokens as $t ) {
			$out  .= $this->text( substr( $text, $pos, $t[0][1] - $pos ) );
			$token = $t[0][0];
			if ( isset( $t[3] ) && '' !== $t[3][0] ) {
				$namespace = ( isset( $t[1] ) && $t[1][1] >= 0 ) ? rtrim( $t[1][0], '/' ) : 'core';
				$attrs     = rtrim( $t[3][0] );
				$token     = substr_replace( $token, $this->block_attrs( $namespace, $t[2][0], $attrs ), $t[3][1] - $t[0][1], strlen( $attrs ) );
			}
			$out .= $token;
			$pos  = $t[0][1] + strlen( $t[0][0] );
		}
		return $out . $this->text( substr( $text, $pos ) );
	}

	private function block_attrs( string $namespace, string $name, string $json ): string {
		$attrs = json_decode( $json );
		if ( ! $attrs instanceof \stdClass ) {
			return $json;
		}
		$before = json_encode( $attrs );
		$skip   = array();

		if ( 'core' === $namespace ) {
			foreach ( self::BLOCK_ATTRS[ $name ] ?? array() as $key => $type ) {
				if ( isset( $attrs->$key ) ) {
					$attrs->$key = $this->typed( $type, $attrs->$key );
					$skip[]      = $key;
				}
			}
			if ( ( 'navigation-link' === $name || 'navigation-submenu' === $name ) && isset( $attrs->id ) ) {
				$skip[] = 'id';
				$kind   = $attrs->kind ?? '';
				if ( 'post-type' === $kind || 'taxonomy' === $kind ) {
					$attrs->id = $this->typed( 'taxonomy' === $kind ? 'term' : 'post', $attrs->id );
				}
			}
			if ( 'latest-posts' === $name && isset( $attrs->categories ) && is_array( $attrs->categories ) ) {
				$skip[] = 'categories';
				foreach ( $attrs->categories as $cat ) {
					if ( $cat instanceof \stdClass && isset( $cat->id ) ) {
						$cat->id = $this->typed( 'term', $cat->id );
					}
				}
			}
			if ( 'latest-posts' === $name && isset( $attrs->categories ) && ! is_array( $attrs->categories ) ) {
				$skip[]            = 'categories';
				$attrs->categories = $this->typed( 'term', $attrs->categories ); // Before WordPress 5.4.
			}
			if ( 'query' === $name && isset( $attrs->query ) && $attrs->query instanceof \stdClass ) {
				$skip[] = 'query';
				$q      = $attrs->query;
				if ( isset( $q->taxQuery ) ) {
					$q->taxQuery = $this->all_of_type( 'term', $q->taxQuery );
				}
				foreach ( array( 'exclude' => 'post', 'parents' => 'post', 'author' => 'user', 'categoryIds' => 'term', 'tagIds' => 'term' ) as $key => $type ) {
					if ( ! empty( $q->$key ) ) {
						$q->$key = $this->typed( $type, $q->$key );
					}
				}
			}
		}

		$attrs = $this->walk( $attrs, $skip );
		if ( json_encode( $attrs ) === $before ) {
			return $json;
		}
		$new = json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $new ) {
			return $json;
		}
		// The escapes serialize_block_attributes() uses to stay safe inside an HTML comment.
		return strtr(
			$new,
			array(
				'\\\\' => '\\u005c',
				'\\"'  => '\\u0022',
				'--'   => '\\u002d\\u002d',
				'<'    => '\\u003c',
				'>'    => '\\u003e',
				'&'    => '\\u0026',
			)
		);
	}

	/** Every ID anywhere inside $node is of the given type (query block taxQuery, old and new formats). */
	private function all_of_type( string $type, $node ) {
		if ( is_array( $node ) ) {
			return $this->typed( $type, $node );
		}
		if ( $node instanceof \stdClass ) {
			foreach ( get_object_vars( $node ) as $k => $v ) {
				$node->$k = $this->all_of_type( $type, $v );
			}
		}
		return $node;
	}

	/** Text between block delimiters. IDs and URLs are matched by separate, non-overlapping patterns. */
	private function text( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		$done = array(); // Finished pieces, held out of the later passes so nothing is mapped twice.
		if ( false !== strpos( $text, '[' ) ) {
			$text = $this->replace(
				'/\[([a-zA-Z][\w-]*)(\s[^\[\]]*)\]/',
				function ( $m ) use ( &$done ) {
					return '[' . $m[1] . $this->shortcode_attrs( $m[1], $m[2], $done ) . ']';
				},
				$text
			);
		}
		// Quote/space boundaries keep file names such as /attachment_12.jpg out.
		$text = $this->replace(
			'/(?<=["\'\s])(wp-image-|wp-att-|(?:caption-)?attachment[_-])(\d+)(?=["\'\s\\\\&])/',
			function ( $m ) {
				$new = $this->soft( 'attachment', (int) $m[2] );
				if ( 0 === $new && 0 === strpos( $m[1], 'wp-' ) ) {
					return ''; // A class naming an image that is not here.
				}
				return $m[1] . ( null === $new ? $m[2] : $new );
			},
			$text
		);
		$text = $this->replace(
			'/<img\b[^>]*>/i',
			fn( $img ) => $this->replace(
				'/(\sdata-(?:attachment-)?id=["\'])(\d+)(?=["\'])/',
				function ( $m ) {
					$new = $this->soft( 'attachment', (int) $m[2] );
					return $m[1] . ( null === $new ? $m[2] : $new );
				},
				$img[0]
			),
			$text
		);
		$text = $this->urls( $text );
		return $done ? strtr( $text, $done ) : $text;
	}

	private function shortcode_attrs( string $tag, string $attrs, array &$done ): string {
		return $this->replace(
			'/([\w-]+)(\s*=\s*)("[^"]*"|\'[^\']*\'|\d[\d,]*(?=[\s\/]|$))/',
			function ( $m ) use ( $tag, &$done ) {
				list( , $name, $eq, $value ) = $m;

				$quote = '"' === $value[0] || "'" === $value[0] ? $value[0] : '';
				$value = $quote ? substr( $value, 1, -1 ) : $value;
				$type  = self::SHORTCODES[ $tag ][ $name ] ?? null;
				if ( $type ) {
					if ( preg_match( self::IDS, $value ) ) {
						$value = $this->id_list( $type, $value );
						$quote = '' === $value ? '"' : $quote;
					}
				} elseif ( preg_match( '/^%(?:5B|7B)/i', $value ) ) {
					// WPBakery param groups are URL-encoded JSON.
					$plain = rawurldecode( $value );
					$json  = $this->json( $plain );
					if ( null !== $json && $json !== $plain ) {
						$token          = "\x02" . count( $done ) . "\x03";
						$done[ $token ] = rawurlencode( $json );
						$value          = $token;
					}
				} elseif ( self::looks_like_media( $name ) && preg_match( '/^([\d\s,]*\d[\s,]*)(\|.*)?$/', $value, $v ) ) {
					$value = $this->soft_list( 'attachment', $v[1] ) . ( $v[2] ?? '' );
				}
				return $name . $eq . $quote . $value . $quote;
			},
			$attrs
		);
	}

	private function urls( string $text ): string {
		if ( false !== strpos( $text, '//' ) || false !== strpos( $text, '\\/\\/' ) ) {
			$text = $this->replace(
				$this->url_regex,
				function ( $m ) {
					$escaped = '\\/' === $m[1];
					$rest    = $escaped ? str_replace( '\\/', '/', $m[3] ) : $m[3];
					$new     = $this->url( $m[2], $rest );
					return null === $new ? $m[0] : ( $escaped ? str_replace( '/', '\\/', $new ) : $new );
				},
				$text
			);
		}
		if ( false !== stripos( $text, '%3A%2F%2F' ) ) {
			// WPBakery and Elementor dynamic tags store URL-encoded links.
			$text = $this->replace(
				$this->encoded_regex,
				function ( $m ) {
					$url = rawurldecode( $m[0] );
					$new = preg_replace_callback(
						$this->url_regex,
						fn( $u ) => $this->url( $u[2], $u[3] ) ?? $u[0],
						$url
					);
					return null === $new || $new === $url ? $m[0] : rawurlencode( $new );
				},
				$text
			);
		}
		if ( $this->relative_regex && false !== strpos( $text, $this->relative_base . '/' ) ) {
			$text = $this->replace(
				$this->relative_regex,
				function ( $m ) {
					$new = $this->upload( ltrim( $m[1], '/' ) );
					return null === $new ? $m[0] : (string) preg_replace( '~^https?://[^/]+~i', '', $new );
				},
				$text
			);
		}
		if ( false !== strpos( $text, '="/' ) || false !== strpos( $text, "='/" ) ) {
			$text = $this->replace(
				'~(?<=href=["\'])/(?!/)[^"\'\s<>]*[?&;](?:' . implode( '|', array_keys( self::LINK_ARGS ) ) . ')=\d+[^"\'\s<>]*~',
				function ( $m ) {
					$rest = $m[0];
					if ( $this->home_path && 0 === strpos( $rest, $this->home_path . '/' ) ) {
						$rest = substr( $rest, strlen( $this->home_path ) );
					}
					return $this->mapper->link( $rest, true ) ?? $m[0];
				},
				$text
			);
		}
		return $text;
	}

	private function url( string $host, string $rest ): ?string {
		$full = $host . $rest;
		foreach ( $this->uploads as $base ) {
			if ( 0 === strncasecmp( $full, $base . '/', strlen( $base ) + 1 ) ) {
				return $this->upload( substr( $full, strlen( $base ) + 1 ) );
			}
		}
		foreach ( $this->homes as $base ) {
			$tail = (string) substr( $full, strlen( $base ) );
			if ( 0 === strncasecmp( $full, $base, strlen( $base ) ) && ( '' === $tail || false !== strpos( '/?#&.;:!', $tail[0] ) ) ) {
				return $this->mapper->link( $tail );
			}
		}
		return null;
	}

	/** Split "2024/01/a.jpg?id=5." into file and tail, map the file, keep the tail. */
	private function upload( string $path ): ?string {
		$tail = '';
		if ( preg_match( '/^(.*?)([?#&;].*)$/s', $path, $m ) ) {
			list( , $path, $tail ) = $m;
		}
		$trimmed = rtrim( $path, '.:!' );
		$tail    = substr( $path, strlen( $trimmed ) ) . $tail;
		if ( '' === $trimmed || '/' === substr( $trimmed, -1 ) ) {
			return null;
		}
		$new = $this->mapper->upload( rawurldecode( $trimmed ) );
		if ( null === $new ) {
			return null;
		}
		// WPBakery background CSS: url(photo.jpg?id=12).
		$tail = $this->replace(
			'/^\?id=(\d+)/',
			fn( $m ) => '?id=' . ( $this->soft( 'attachment', (int) $m[1] ) ?? $m[1] ),
			$tail
		);
		return $new . $tail;
	}

	/** preg_replace_callback that returns the input when PCRE gives up on it. */
	private function replace( string $regex, callable $callback, string $text ): string {
		$out = preg_replace_callback( $regex, $callback, $text );
		return null === $out ? $text : $out;
	}
}
