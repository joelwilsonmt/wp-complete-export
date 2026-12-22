<?php
namespace WPCompleteExport;

defined( 'ABSPATH' ) || exit;

/** Which post types can travel, and registration of types the receiving site lacks. */
final class Types {
	/** Internal, derived, handled another way (ACF definitions, media), or records about customers. */
	private const EXCLUDED = array(
		'attachment', 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'wp_template',
		'wp_template_part', 'wp_font_family', 'wp_font_face', 'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy',
		'acf-ui-options-page', '_pods_pod', '_pods_group', '_pods_field', '_pods_template', 'scheduled-action',
		'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription', 'shop_webhook', 'wc_booking', 'wc_user_membership',
		'edd_payment', 'edd_log', 'give_payment', 'give_forms_donors', 'mc4wp-log', 'flamingo_inbound', 'flamingo_outbound', 'flamingo_contact',
		'feedback', 'nf_sub', 'wpforms_log', 'wpcf7s', 'frm_logs', 'llms_order', 'sfwd-transactions', 'mepr-transaction', 'tribe_rsvp_attendees',
		'tribe_tpp_attendees', 'tec_tc_order', 'tec_tc_attendee', 'tribe_tpp_orders', 'jetpack_tos',
	);

	/** Types without public pages that are known to hold site content only. */
	private const CONTENT = array(
		'nav_menu_item', 'wp_block', 'wp_navigation', 'custom_css', 'elementor_library', 'elementor_snippet', 'e-landing-page', 'e-floating-buttons',
		'fl-builder-template', 'fl-theme-layout', 'bricks_template', 'et_pb_layout', 'et_template', 'et_theme_builder', 'et_header_layout',
		'et_body_layout', 'et_footer_layout', 'vc_grid_item', 'breakdance_template', 'product_variation', 'wpcf7_contact_form', 'wpforms', 'mc4wp-form',
	);

	/** Argument => validator. Definitions come from an uploaded file, so nothing is taken on trust. */
	private const COMMON_ARGS = array(
		'label'              => 'text',
		'labels'             => 'texts',
		'description'        => 'html',
		'public'             => 'bool',
		'hierarchical'       => 'bool',
		'publicly_queryable' => 'bool',
		'show_ui'            => 'bool',
		'show_in_menu'       => 'bool', // A parent menu may not exist here, so a string becomes true.
		'show_in_nav_menus'  => 'bool',
		'show_in_rest'       => 'bool',
		'rest_base'          => 'slug',
		'rest_namespace'     => 'slug',
		'rewrite'            => 'rewrite',
		'query_var'          => 'slug',
		'restricted'         => 'bool',
	);
	private const POST_TYPE_ARGS = array(
		'exclude_from_search' => 'bool',
		'show_in_admin_bar'   => 'bool',
		'menu_position'       => 'int',
		'menu_icon'           => 'icon',
		'has_archive'         => 'slug',
		'can_export'          => 'bool',
		'delete_with_user'    => 'bool',
		'template'            => 'template',
		'template_lock'       => 'slug',
		'supports'            => 'supports',
		'taxonomies'          => 'names',
	);
	private const TAXONOMY_ARGS = array(
		'show_tagcloud'      => 'bool',
		'show_in_quick_edit' => 'bool',
		'show_admin_column'  => 'bool',
		'object_type'        => 'names',
	);

	private const POST_CAPS = array( 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'create_posts' );
	private const TERM_CAPS = array( 'manage_terms', 'edit_terms', 'delete_terms', 'assign_terms' );

	/** @var array<string,array<string,bool>> What register_imported() registered in this request. */
	private static array $ours = array();

	public static function is_allowed( string $type ): bool {
		$excluded = self::EXCLUDED;
		if ( function_exists( 'wc_get_order_types' ) ) {
			$excluded = array_merge( $excluded, wc_get_order_types() );
		}
		return ! in_array( $type, (array) apply_filters( 'wpce_excluded_post_types', $excluded ), true );
	}

	/** Not visible on the site and not known: it could hold form entries, orders or logs. */
	public static function is_sensitive( string $type ): bool {
		$object = get_post_type_object( $type );
		return $object && ! $object->public && ! in_array( $type, self::CONTENT, true );
	}

	/** @return array<string,array{label:string,count:int,sensitive:bool}> Exportable types that have content. */
	public static function available(): array {
		$out = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( ! self::is_allowed( $type->name ) ) {
				continue;
			}
			$counts = (array) wp_count_posts( $type->name );
			unset( $counts['auto-draft'], $counts['trash'] );
			$count = (int) array_sum( $counts );
			if ( $count ) {
				$out[ $type->name ] = array(
					'label'     => (string) $type->labels->name,
					'count'     => $count,
					'sensitive' => self::is_sensitive( $type->name ),
				);
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------- export */

	/**
	 * @param string[] $post_types
	 * @param string[] $taxonomies Extra taxonomies, reached through fields rather than post types.
	 */
	public static function definitions( array $post_types, array $taxonomies = array() ): array {
		$out = array(
			'post_types' => array(),
			'taxonomies' => array(),
		);
		foreach ( $post_types as $name ) {
			$object = get_post_type_object( $name );
			if ( ! $object ) {
				continue;
			}
			if ( ! $object->_builtin ) {
				$args                       = self::pick( $object, self::COMMON_ARGS + self::POST_TYPE_ARGS );
				$args['supports']           = self::supports( $name );
				$args['taxonomies']         = get_object_taxonomies( $name );
				$args['restricted']         = ! in_array( $object->cap->edit_posts, array( 'edit_posts', 'edit_pages' ), true ) || self::custom_rest( $object );
				$out['post_types'][ $name ] = $args;
			}
			$taxonomies = array_merge( $taxonomies, get_object_taxonomies( $name ) );
		}
		foreach ( array_unique( $taxonomies ) as $name ) {
			$tax = get_taxonomy( $name );
			if ( $tax && ! $tax->_builtin ) {
				$args                       = self::pick( $tax, self::COMMON_ARGS + self::TAXONOMY_ARGS );
				$args['object_type']        = array_values( $tax->object_type );
				$args['restricted']         = 'manage_categories' !== $tax->cap->manage_terms || 'edit_posts' !== $tax->cap->assign_terms || self::custom_rest( $tax );
				$out['taxonomies'][ $name ] = $args;
			}
		}
		return $out;
	}

	private static function custom_rest( object $type ): bool {
		return ! empty( $type->show_in_rest ) && ! empty( $type->rest_controller_class ) && 0 !== strpos( (string) $type->rest_controller_class, 'WP_REST_' );
	}

	private static function pick( object $object, array $args ): array {
		$out = array();
		foreach ( array_keys( $args ) as $key ) {
			$value = $object->$key ?? null;
			if ( null !== $value && ! $value instanceof \Closure ) {
				$out[ $key ] = json_decode( (string) wp_json_encode( $value ), true );
			}
		}
		return $out;
	}

	private static function supports( string $type ): array {
		$out = array();
		foreach ( get_all_post_type_supports( $type ) as $feature => $value ) {
			if ( true === $value ) {
				$out[] = $feature;
			} else {
				$out[ $feature ] = $value[0] ?? $value;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------- import */

	/** @return array{post_types:string[],taxonomies:string[]} Defined in the package but not registered here. */
	public static function missing( array $definitions ): array {
		return array(
			'post_types' => array_values( array_filter( array_map( 'strval', array_keys( $definitions['post_types'] ?? array() ) ), static fn( $t ) => ! post_type_exists( $t ) ) ),
			'taxonomies' => array_values( array_filter( array_map( 'strval', array_keys( $definitions['taxonomies'] ?? array() ) ), static fn( $t ) => ! taxonomy_exists( $t ) ) ),
		);
	}

	/**
	 * Register what is missing, and keep registering it on every request until something else does.
	 *
	 * @param bool $refresh Also replace definitions an earlier import saved, when nothing else provides them.
	 * @return string[] Messages for the report.
	 */
	public static function adopt( array $definitions, bool $refresh ): array {
		$log    = array();
		$saved  = (array) get_option( 'wpce_registered', array() );
		$before = $saved;
		foreach ( array( 'taxonomies' => 'Taxonomy', 'post_types' => 'Post type' ) as $kind => $label ) {
			foreach ( (array) ( $definitions[ $kind ] ?? array() ) as $name => $args ) {
				$name   = (string) $name;
				$exists = 'post_types' === $kind ? post_type_exists( $name ) : taxonomy_exists( $name );
				if ( $exists && ! ( $refresh && isset( self::$ours[ $kind ][ $name ] ) ) ) {
					continue;
				}
				try {
					$args = self::clean( $kind, $name, (array) $args );
					if ( ! $exists ) {
						self::register( $kind, $name, $args );
					}
				} catch ( \Throwable $e ) {
					$log[] = "$label \"$name\" could not be registered: " . $e->getMessage();
					continue;
				}
				// Saved only once it has proved that it registers without errors.
				$saved[ $kind ][ $name ] = $args;
				if ( ! $exists && ! empty( $args['restricted'] ) ) {
					$log[] = "$label \"$name\" had special permissions on the source site. Only administrators can manage it here until your theme or a plugin registers it.";
				}
			}
		}
		if ( $saved !== $before ) {
			update_option( 'wpce_registered', $saved );
			delete_option( 'rewrite_rules' ); // Rebuilt on the next request.
		}
		return $log;
	}

	public static function register_imported(): void {
		$saved = (array) get_option( 'wpce_registered', array() );
		foreach ( array( 'taxonomies', 'post_types' ) as $kind ) {
			foreach ( (array) ( $saved[ $kind ] ?? array() ) as $name => $args ) {
				$name = (string) $name;
				if ( 'post_types' === $kind ? post_type_exists( $name ) : taxonomy_exists( $name ) ) {
					continue;
				}
				try {
					self::register( $kind, $name, self::clean( $kind, $name, (array) $args ) );
				} catch ( \Throwable $e ) {
					continue; // One bad definition must not take the site down.
				}
			}
		}
	}

	private static function register( string $kind, string $name, array $args ): void {
		$restricted = ! empty( $args['restricted'] );
		unset( $args['restricted'] );
		if ( $restricted ) {
			// The real capabilities may not exist here, and the default ones would let every Editor in.
			$args['show_in_rest'] = false;
			$args['capabilities'] = array_fill_keys( 'post_types' === $kind ? self::POST_CAPS : self::TERM_CAPS, 'manage_options' );
		}
		if ( 'taxonomies' === $kind ) {
			$objects = (array) ( $args['object_type'] ?? array() );
			unset( $args['object_type'] );
			$result = register_taxonomy( $name, $objects, $args );
		} else {
			if ( $restricted ) {
				$args['capability_type'] = array( 'wpce_restricted', 'wpce_restricteds' );
				$args['map_meta_cap']    = true;
			}
			$result = register_post_type( $name, $args );
		}
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( $result->get_error_message() );
		}
		self::$ours[ $kind ][ $name ] = true;
	}

	private static function clean( string $kind, string $name, array $args ): array {
		if ( sanitize_key( $name ) !== $name || '' === $name ) {
			throw new \RuntimeException( 'invalid name' );
		}
		$out = array();
		foreach ( self::COMMON_ARGS + ( 'post_types' === $kind ? self::POST_TYPE_ARGS : self::TAXONOMY_ARGS ) as $key => $check ) {
			if ( isset( $args[ $key ] ) ) {
				$value = self::valid( $check, $args[ $key ] );
				if ( null !== $value ) {
					$out[ $key ] = $value;
				}
			}
		}
		return $out;
	}

	/** Null when the value is not of the expected kind. */
	private static function valid( string $check, $v ) {
		switch ( $check ) {
			case 'bool':
				return is_scalar( $v ) ? (bool) $v : null;
			case 'int':
				return is_numeric( $v ) ? (int) $v : null;
			case 'text':
				return is_string( $v ) ? sanitize_text_field( $v ) : null;
			case 'html':
				return is_string( $v ) ? wp_kses_post( $v ) : null;
			case 'texts':
				return is_array( $v ) ? array_map( 'sanitize_text_field', array_filter( $v, 'is_string' ) ) : null;
			case 'names':
				return is_array( $v ) ? array_values( array_filter( $v, static fn( $n ) => is_string( $n ) && sanitize_key( $n ) === $n ) ) : null;
			case 'slug':
				return is_bool( $v ) || ( is_string( $v ) && preg_match( '~^[\w\-./%]*$~u', $v ) ) ? $v : null;
			case 'icon':
				if ( ! is_string( $v ) || 'none' === $v || preg_match( '~^(?:dashicons-[\w-]+|data:image/svg\+xml;base64,[A-Za-z0-9+/=]+)$~D', $v ) ) {
					return is_string( $v ) ? $v : null;
				}
				return esc_url_raw( $v );
			case 'rewrite':
				if ( ! is_array( $v ) ) {
					return is_bool( $v ) ? $v : null;
				}
				$out = array();
				if ( isset( $v['slug'] ) && is_string( $v['slug'] ) && self::valid( 'slug', $v['slug'] ) ) {
					$out['slug'] = $v['slug'];
				}
				foreach ( array( 'with_front', 'feeds', 'pages', 'hierarchical' ) as $k ) {
					if ( isset( $v[ $k ] ) && is_scalar( $v[ $k ] ) ) {
						$out[ $k ] = (bool) $v[ $k ];
					}
				}
				if ( isset( $v['ep_mask'] ) && is_numeric( $v['ep_mask'] ) ) {
					$out['ep_mask'] = (int) $v['ep_mask'];
				}
				return $out;
			case 'supports':
				if ( ! is_array( $v ) ) {
					return null;
				}
				$out = array();
				foreach ( $v as $k => $feature ) {
					if ( is_int( $k ) && is_string( $feature ) ) {
						$out[] = sanitize_key( $feature );
					} elseif ( is_string( $k ) && is_array( $feature ) ) {
						$out[ sanitize_key( $k ) ] = array_filter( $feature, 'is_scalar' );
					}
				}
				return $out;
			case 'template':
				return is_array( $v ) && array_filter( $v, 'is_array' ) === $v ? $v : null;
		}
		return null;
	}

	/** Problems with an ACF post type, taxonomy or field group that would break ACF. Empty when fine. */
	public static function acf_problem( string $kind, array $item ): string {
		$arrays = 'acf-field-group' === $kind ? array( 'fields', 'location' ) : array( 'labels', 'rewrite', 'capabilities', 'supports', 'taxonomies', 'object_type', 'default_term' );
		$either = array( 'menu_icon', 'hide_on_screen', 'sort', 'default_term', 'modified', 'private', 'local', 'show_in_menu' );
		if ( empty( $item['key'] ) || ! is_string( $item['key'] ) ) {
			return 'it has no key';
		}
		foreach ( $item as $key => $value ) {
			if ( in_array( $key, $either, true ) || null === $value || '' === $value ) {
				continue;
			}
			if ( is_array( $value ) !== in_array( $key, $arrays, true ) ) {
				return "\"$key\" is malformed";
			}
		}
		return '';
	}
}
