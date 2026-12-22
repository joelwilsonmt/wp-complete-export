<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/** Works out which meta keys hold IDs, from the field plugins active on the source site. */
final class FieldRules {
	private const POST = array(
		'_thumbnail_id'                          => 'attachment',
		'_product_image_gallery'                 => 'attachment',
		'_yoast_wpseo_opengraph-image-id'        => 'attachment',
		'_yoast_wpseo_twitter-image-id'          => 'attachment',
		'_yoast_wpseo_primary_*'                 => 'term',
		'rank_math_facebook_image_id'            => 'attachment',
		'rank_math_twitter_image_id'             => 'attachment',
		'rank_math_primary_*'                    => 'term',
		'_seopress_social_fb_img_attachment_id'  => 'attachment',
		'_seopress_social_twitter_img_attachment_id' => 'attachment',
		'_seopress_robots_primary_cat'           => 'term',
		'_menu_item_menu_item_parent'            => 'post',
		'_children'                              => 'post',
		'_upsell_ids'                            => 'post',
		'_crosssell_ids'                         => 'post',
	);
	private const TERM   = array( 'thumbnail_id' => 'attachment' );
	private const COUPON = array(
		'product_ids'                => 'post',
		'exclude_product_ids'        => 'post',
		'product_categories'         => 'term',
		'exclude_product_categories' => 'term',
	);

	/** @param string[] $problems Filled with messages about field plugins that could not be read. */
	public static function build( array &$problems = array() ): array {
		$rules = array(
			'post'             => self::POST,
			'term'             => self::TERM,
			'post:shop_coupon' => self::COUPON,
		);
		foreach ( array( 'meta_box', 'pods', 'carbon' ) as $source ) {
			try {
				foreach ( self::$source() as $object => $found ) {
					$rules[ $object ] = $found + $rules[ $object ];
				}
			} catch ( \Throwable $e ) {
				// The plugin changed its API. Key-name detection still applies.
				$problems[] = str_replace( '_', ' ', $source ) . ' field definitions could not be read (' . $e->getMessage() . '). List fields that hold IDs under Settings.';
			}
		}
		foreach ( self::user_keys() as $key => $type ) {
			$rules['post'] = array( $key => $type ) + $rules['post'];
			$rules['term'] = array( $key => $type ) + $rules['term'];
		}
		/**
		 * Declare meta keys that hold IDs.
		 *
		 * @param array $rules [ 'post' => [ key => attachment|post|term|user|ignore ], 'term' => [...] ]. "post:<type>" limits rules to one post type. Keys may use * wildcards.
		 */
		return (array) apply_filters( 'wpce_meta_rules', $rules );
	}

	/** Lines of "key = type" from the settings tab. */
	public static function user_keys(): array {
		return self::parse( (string) get_option( 'wpce_meta_keys', '' ) )[0];
	}

	/** @return array{0:array<string,string>,1:string[]} Rules, and the lines that make no sense. */
	public static function parse( string $text ): array {
		$out = array();
		$bad = array();
		foreach ( preg_split( '/\R/', $text ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			if ( preg_match( '/^\s*([^\s=]+)\s*(?:=\s*(image|attachment|post|term|user|ignore)\s*)?$/i', $line, $m ) ) {
				$type         = strtolower( $m[2] ?? 'attachment' );
				$out[ $m[1] ] = 'image' === $type ? 'attachment' : $type;
			} else {
				$bad[] = trim( $line );
			}
		}
		return array( $out, $bad );
	}

	private static function meta_box(): array {
		if ( ! function_exists( 'rwmb_get_registry' ) ) {
			return array();
		}
		$out = array();
		foreach ( array( 'post', 'term' ) as $object ) {
			$out[ $object ] = array();
			foreach ( (array) rwmb_get_registry( 'field' )->get_by_object_type( $object ) as $fields ) {
				$out[ $object ] += self::meta_box_fields( (array) $fields );
			}
		}
		return $out;
	}

	private static function meta_box_fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$type = (string) ( $field['type'] ?? '' );
			$id   = (string) ( $field['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			if ( in_array( $type, array( 'image', 'image_advanced', 'image_upload', 'plupload_image', 'single_image', 'file', 'file_advanced', 'file_upload', 'video' ), true ) ) {
				$out[ $id ] = 'attachment';
			} elseif ( 'post' === $type || 'user' === $type ) {
				$out[ $id ] = $type;
			} elseif ( 'taxonomy_advanced' === $type ) {
				$out[ $id ] = 'term';
			} elseif ( 'group' === $type ) {
				$out[ $id ] = array( 'fields' => self::meta_box_fields( (array) ( $field['fields'] ?? array() ) ) );
			}
		}
		return $out;
	}

	private static function pods(): array {
		if ( ! function_exists( 'pods_api' ) ) {
			return array();
		}
		$out = array(
			'post' => array(),
			'term' => array(),
		);
		foreach ( (array) pods_api()->load_pods( array( 'type' => array( 'post_type', 'taxonomy' ) ) ) as $pod ) {
			$object = 'taxonomy' === $pod['type'] ? 'term' : 'post';
			foreach ( (array) $pod['fields'] as $field ) {
				$type = null;
				if ( 'file' === $field['type'] ) {
					$type = 'attachment';
				} elseif ( 'pick' === $field['type'] ) {
					$map  = array( 'post_type' => 'post', 'media' => 'attachment', 'taxonomy' => 'term', 'user' => 'user' );
					$type = $map[ (string) ( $field['pick_object'] ?? '' ) ] ?? null;
				}
				if ( $type ) {
					$out[ $object ][ $field['name'] ]            = $type;
					$out[ $object ][ '_pods_' . $field['name'] ] = $type;
				}
			}
		}
		return $out;
	}

	private static function carbon(): array {
		if ( ! class_exists( '\Carbon_Fields\Carbon_Fields' ) ) {
			return array();
		}
		$out = array(
			'post' => array(),
			'term' => array(),
		);
		foreach ( \Carbon_Fields\Carbon_Fields::resolve( 'container_repository' )->get_containers() as $container ) {
			$object = array( 'post_meta' => 'post', 'term_meta' => 'term' )[ $container->type ] ?? null;
			if ( $object ) {
				$out[ $object ] += self::carbon_fields( $container->get_fields() );
			}
		}
		return $out;
	}

	private static function carbon_fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$name = ltrim( $field->get_base_name(), '_' );
			if ( in_array( $field->get_type(), array( 'image', 'file', 'media_gallery' ), true ) ) {
				$out += array_fill_keys( array( "_$name", "_$name|||*|value", "*|$name|*|value", "*:$name|*|value" ), 'attachment' );
			}
			if ( method_exists( $field, 'get_groups' ) ) {
				foreach ( (array) $field->get_groups() as $group ) {
					$out += self::carbon_fields( $group->get_fields() );
				}
			}
		}
		return $out;
	}
}
