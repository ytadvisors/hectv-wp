<?php
/**
 * Git-canonical ACF field groups for HECMedia / HECTV.
 *
 * Source of truth for field shapes lives in acf-field-groups.json (export from
 * production admin on 2026-08-01). Registration rules:
 *
 *  1. Prefer the production group key / field keys from that export so existing
 *     post meta continues to resolve (no key remapping).
 *  2. Register every exported group as one complete same-key local group. The
 *     local definition overlays a database copy instead of creating a second
 *     metabox, so PHP and GraphQL cannot drift from admin-created definitions.
 *  3. Always ensure the git-owned Trending fields (`is_trending` and
 *     `trending_order`) are nested in that complete Post Details definition.
 *  4. If an older database group has the same title under a different group
 *     key, reuse that active key while retaining the exported field keys.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keep the ACF field-definition UI closed while Git owns the schema.
 *
 * This hides the top-level "Custom Fields" admin menu only. It does not hide
 * About, Contact, Post Details, or any other content fields from their normal
 * post/page edit screens. A deliberate maintenance session can opt in from
 * wp-config.php, export the complete definitions, and then turn the flag off.
 *
 * @return bool
 */
function hectv_cms_show_acf_schema_admin() {
	return defined( 'HECTV_ALLOW_ACF_SCHEMA_ADMIN' ) && HECTV_ALLOW_ACF_SCHEMA_ADMIN === true;
}

add_filter( 'acf/settings/show_admin', 'hectv_cms_show_acf_schema_admin', 99 );

/** Production Post Details group key (from admin export). */
define( 'HECTV_ACF_POST_DETAILS_KEY', 'group_5a9bf131f2b91' );

/** Git-owned Trending field key. */
define( 'HECTV_ACF_IS_TRENDING_KEY', 'field_hectv_is_trending' );

/** Git-owned per-post Trending order field key. */
define( 'HECTV_ACF_TRENDING_ORDER_KEY', 'field_hectv_trending_order' );

/**
 * Path to the exported field-group JSON.
 *
 * @return string
 */
function hectv_cms_acf_export_path() {
	return HECTV_CMS_FIELDS_DIR . '/acf-field-groups.json';
}

/**
 * Load the exported ACF field groups.
 *
 * @return array<int, array<string, mixed>>
 */
function hectv_cms_load_acf_export() {
	static $cache = null;
	if ( $cache !== null ) {
		return $cache;
	}

	$path = hectv_cms_acf_export_path();
	if ( ! is_readable( $path ) ) {
		$cache = array();
		return $cache;
	}

	$raw = file_get_contents( $path );
	if ( $raw === false || $raw === '' ) {
		$cache = array();
		return $cache;
	}

	$data = json_decode( $raw, true );
	if ( ! is_array( $data ) ) {
		$cache = array();
		return $cache;
	}

	// Export is a list of groups (ACF Tools → Export).
	$groups = array();
	foreach ( $data as $item ) {
		if ( is_array( $item ) && ! empty( $item['key'] ) && ! empty( $item['title'] ) ) {
			$groups[] = $item;
		}
	}

	$cache = $groups;
	return $cache;
}

/**
 * Trending field definition (git-owned; not in the legacy admin export).
 *
 * @param string $parent_group_key Parent field group key.
 * @return array<string, mixed>
 */
function hectv_cms_is_trending_field( $parent_group_key ) {
	return array(
		'key'           => HECTV_ACF_IS_TRENDING_KEY,
		'parent'        => $parent_group_key,
		'label'         => 'Trending',
		'name'          => HECTV_META_IS_TRENDING,
		'type'          => 'true_false',
		'instructions'  => 'Include this post in the Trending Now rail.',
		'required'      => 0,
		'ui'            => 1,
		'default_value' => 0,
		'message'       => '',
		'wrapper'       => array(
			'width' => '',
			'class' => '',
			'id'    => '',
		),
	);
}

/**
 * Per-post display position for Trending Now.
 *
 * @param string $parent_group_key Parent field group key.
 * @return array<string, mixed>
 */
function hectv_cms_trending_order_field( $parent_group_key ) {
	return array(
		'key'               => HECTV_ACF_TRENDING_ORDER_KEY,
		'parent'            => $parent_group_key,
		'label'             => 'Trending order',
		'name'              => HECTV_META_TRENDING_ORDER,
		'type'              => 'number',
		'instructions'      => 'Used only when Trending is Yes. Position in the Trending Now list: 1 is first, 2 is second, and so on. Use 0 or leave empty for an unordered position.',
		'required'          => 0,
		// Zero is the legacy/unordered sentinel. Rejecting it causes ACF's
		// Gutenberg meta-box request to fail as a whole, silently discarding
		// otherwise valid image and video ID edits on existing posts.
		'min'               => 0,
		'step'              => 1,
		'default_value'     => '',
		// Keep this visible in the legacy ACF/Gutenberg compatibility UI. ACF
		// 5.6.9 does not reliably reveal a locally injected conditional sibling
		// after its true/false control changes in the block editor.
		'conditional_logic' => 0,
		'wrapper'           => array(
			'width' => '',
			'class' => '',
			'id'    => '',
		),
	);
}

/**
 * Inject both Trending controls into a Post Details group if missing.
 *
 * @param array<string, mixed> $group Field group.
 * @return array<string, mixed>
 */
function hectv_cms_with_trending_controls( array $group ) {
	$fields       = isset( $group['fields'] ) && is_array( $group['fields'] ) ? $group['fields'] : array();
	$has_trending = false;
	$has_order    = false;
	foreach ( $fields as $field ) {
		if (
			( isset( $field['name'] ) && $field['name'] === HECTV_META_IS_TRENDING )
			|| ( isset( $field['key'] ) && $field['key'] === HECTV_ACF_IS_TRENDING_KEY )
		) {
			$has_trending = true;
		}
		if (
			( isset( $field['name'] ) && $field['name'] === HECTV_META_TRENDING_ORDER )
			|| ( isset( $field['key'] ) && $field['key'] === HECTV_ACF_TRENDING_ORDER_KEY )
		) {
			$has_order = true;
		}
	}
	if ( $has_trending && $has_order ) {
		return $group;
	}

	$trending = hectv_cms_is_trending_field( $group['key'] );
	$order    = hectv_cms_trending_order_field( $group['key'] );
	unset( $trending['parent'], $order['parent'] ); // Parent is implied under group.fields.

	$out                = array();
	$trending_inserted  = $has_trending;
	$order_inserted     = $has_order;
	foreach ( $fields as $field ) {
		$field_name = isset( $field['name'] ) ? (string) $field['name'] : '';
		if ( ! $trending_inserted && $field_name === HECTV_META_TRENDING_ORDER ) {
			$out[]              = $trending;
			$trending_inserted = true;
		}
		$out[] = $field;
		if ( ! $order_inserted && $field_name === HECTV_META_IS_TRENDING ) {
			$out[]          = $order;
			$order_inserted = true;
		}
		if ( $field_name === 'is_video' && ! $trending_inserted ) {
			$out[]              = $trending;
			$trending_inserted = true;
			if ( ! $order_inserted ) {
				$out[]          = $order;
				$order_inserted = true;
			}
		}
	}
	if ( ! $trending_inserted ) {
		array_unshift( $out, $trending );
		$trending_inserted = true;
	}
	if ( ! $order_inserted ) {
		$trending_index = null;
		foreach ( $out as $index => $field ) {
			if ( isset( $field['name'] ) && $field['name'] === HECTV_META_IS_TRENDING ) {
				$trending_index = $index;
				break;
			}
		}
		if ( $trending_index === null ) {
			$out[] = $order;
		} else {
			array_splice( $out, $trending_index + 1, 0, array( $order ) );
		}
	}

	$group['fields'] = $out;
	return $group;
}

/**
 * Keep the YouTube and Vimeo inputs visible in the block editor.
 *
 * ACF 5.6.9 does not reliably reveal conditionally hidden fields from a
 * git-registered local overlay after the Is Video control changes in
 * Gutenberg. Editors can therefore see the rest of Post Details but never
 * reach either video ID input. Keep these two inputs visible and explain when
 * they apply; the stored meta keys and frontend contract remain unchanged.
 *
 * @param array<string, mixed> $group Field group.
 * @return array<string, mixed>
 */
function hectv_cms_keep_video_id_fields_visible( array $group ) {
	if ( ! isset( $group['fields'] ) || ! is_array( $group['fields'] ) ) {
		return $group;
	}

	$instructions = array(
		HECTV_META_YOUTUBE_ID => 'For video posts only. Enter the YouTube video ID (the value after v= or youtu.be/), not the full URL.',
		HECTV_META_VIMEO_ID   => 'For video posts only. Enter the numeric Vimeo video ID, not the full URL.',
	);

	foreach ( $group['fields'] as &$field ) {
		$name = isset( $field['name'] ) ? (string) $field['name'] : '';
		if ( ! isset( $instructions[ $name ] ) ) {
			continue;
		}

		$field['conditional_logic'] = 0;
		$field['instructions']      = $instructions[ $name ];
	}
	unset( $field );

	return $group;
}

/**
 * Normalize an export group for acf_add_local_field_group.
 *
 * @param array<string, mixed> $group Export group.
 * @return array<string, mixed>
 */
function hectv_cms_normalize_local_group( array $group ) {
	// Ensure required local-group flags exist without clobbering export values.
	if ( ! isset( $group['active'] ) ) {
		$group['active'] = true;
	}
	if ( ! isset( $group['menu_order'] ) ) {
		$group['menu_order'] = 0;
	}
	if ( ! isset( $group['position'] ) ) {
		$group['position'] = 'normal';
	}
	if ( ! isset( $group['style'] ) ) {
		$group['style'] = 'default';
	}
	if ( ! isset( $group['label_placement'] ) ) {
		$group['label_placement'] = 'top';
	}
	if ( ! isset( $group['instruction_placement'] ) ) {
		$group['instruction_placement'] = 'label';
	}
	if ( ! array_key_exists( 'show_in_rest', $group ) ) {
		$group['show_in_rest'] = 0;
	}

	if ( isset( $group['position'] ) && $group['position'] === 'acf_after_title' ) {
		// Gutenberg's legacy-metabox compatibility layer renders the standard
		// `normal` and `side` contexts, but it never runs ACF 5.6.9's custom
		// `acf_after_title` context. Move any `acf_after_title` panel (Post Details,
		// Event Details, etc.) into `normal` so its fields are never dropped.
		$group['position'] = 'normal';
	}

	if ( isset( $group['title'] ) && $group['title'] === 'Post Details' ) {
		$group = hectv_cms_with_trending_controls( $group );
		$group = hectv_cms_keep_video_id_fields_visible( $group );
	}

	return $group;
}

/**
 * Index currently known ACF field groups by key and title.
 *
 * @return array{by_key: array<string, array>, by_title: array<string, array>}
 */
function hectv_cms_existing_acf_groups_index() {
	$by_key   = array();
	$by_title = array();

	if ( ! function_exists( 'acf_get_field_groups' ) ) {
		return array(
			'by_key'   => $by_key,
			'by_title' => $by_title,
		);
	}

	// Empty args returns all groups (DB + already-local).
	foreach ( (array) acf_get_field_groups() as $group ) {
		if ( ! is_array( $group ) ) {
			continue;
		}
		if ( ! empty( $group['key'] ) ) {
			$by_key[ (string) $group['key'] ] = $group;
		}
		if ( ! empty( $group['title'] ) ) {
			$by_title[ (string) $group['title'] ] = $group;
		}
	}

	return array(
		'by_key'   => $by_key,
		'by_title' => $by_title,
	);
}

/**
 * Locate the Post Details group key currently active (export, DB, or none).
 *
 * @return string|null
 */
function hectv_cms_post_details_group_key() {
	$index = hectv_cms_existing_acf_groups_index();
	if ( isset( $index['by_key'][ HECTV_ACF_POST_DETAILS_KEY ] ) ) {
		return HECTV_ACF_POST_DETAILS_KEY;
	}
	if ( isset( $index['by_title']['Post Details']['key'] ) ) {
		return (string) $index['by_title']['Post Details']['key'];
	}
	return null;
}

/**
 * Whether a field name already exists on a group.
 *
 * @param string $group_key  ACF group key.
 * @param string $field_name Field name.
 * @return bool
 */
function hectv_cms_group_has_field( $group_key, $field_name ) {
	if ( ! function_exists( 'acf_get_fields' ) ) {
		return false;
	}

	foreach ( (array) acf_get_fields( $group_key ) as $field ) {
		if ( isset( $field['name'] ) && $field['name'] === $field_name ) {
			return true;
		}
	}

	return false;
}

/**
 * Track field-group keys registered from the git-canonical export.
 *
 * ACF 5.6.9 appends local groups only when their key is absent from the
 * database result. When a disabled or stale database group has the same key,
 * ACF keeps the database record and silently ignores the local definition.
 * Keeping the exact registered keys lets the later field-group filter replace
 * only HEC-owned groups without affecting local groups owned by other plugins.
 *
 * @param string|null $key Newly registered canonical group key.
 * @return array<int, string>
 */
function hectv_cms_registered_acf_group_keys( $key = null ) {
	static $keys = array();

	if ( is_string( $key ) && $key !== '' ) {
		$keys[ $key ] = true;
	}

	return array_keys( $keys );
}

/**
 * Make git-canonical local groups authoritative over same-key DB records.
 *
 * This runs after ACF's own priority-20 local-group filter. It replaces an
 * existing same-key row (including an `acf-disabled` row) with the complete
 * active local definition, and appends a canonical local group when the DB row
 * is missing. Local groups not registered by this plugin are left untouched.
 *
 * @param array<int, array<string, mixed>> $field_groups ACF field groups.
 * @return array<int, array<string, mixed>>
 */
function hectv_cms_prefer_registered_local_groups( $field_groups ) {
	if ( ! is_array( $field_groups ) || ! function_exists( 'acf_get_local_field_group' ) ) {
		return $field_groups;
	}

	$canonical = array();
	foreach ( hectv_cms_registered_acf_group_keys() as $key ) {
		$local = acf_get_local_field_group( $key );
		if ( is_array( $local ) && ! empty( $local['key'] ) ) {
			$canonical[ (string) $local['key'] ] = $local;
		}
	}

	if ( empty( $canonical ) ) {
		return $field_groups;
	}

	$out = array();
	foreach ( $field_groups as $group ) {
		$key = is_array( $group ) && ! empty( $group['key'] ) ? (string) $group['key'] : '';
		if ( $key !== '' && isset( $canonical[ $key ] ) ) {
			$out[] = $canonical[ $key ];
			unset( $canonical[ $key ] );
			continue;
		}
		$out[] = $group;
	}

	foreach ( $canonical as $group ) {
		$out[] = $group;
	}

	return $out;
}

add_filter( 'acf/get_field_groups', 'hectv_cms_prefer_registered_local_groups', 30 );

/**
 * Register complete git-canonical groups and ensure Trending.
 *
 * ACF local groups with the same key as a database group are overlays, not
 * duplicates. Registering the entire group is essential: a partial local group
 * can shadow database children, while skipping a database-owned group lets PHP,
 * GraphQL, and the editor silently drift apart.
 */
function hectv_cms_register_acf_groups() {
	if ( ! function_exists( 'acf_add_local_field' ) || ! function_exists( 'acf_add_local_field_group' ) ) {
		return;
	}

	$export = hectv_cms_load_acf_export();
	$index  = hectv_cms_existing_acf_groups_index();
	$registered_post_details_key = null;

	foreach ( $export as $group ) {
		$key   = isset( $group['key'] ) ? (string) $group['key'] : '';
		$title = isset( $group['title'] ) ? (string) $group['title'] : '';
		if ( $key === '' || $title === '' ) {
			continue;
		}

		// Reuse an existing same-title group key to avoid a duplicate metabox when
		// an older database import used a different group key. Field keys from the
		// export remain unchanged, preserving all existing ACF reference metadata.
		if ( ! isset( $index['by_key'][ $key ] ) && isset( $index['by_title'][ $title ]['key'] ) ) {
			$group['key'] = (string) $index['by_title'][ $title ]['key'];
		}

		$local = hectv_cms_normalize_local_group( $group );
		acf_add_local_field_group( $local );
		hectv_cms_registered_acf_group_keys( (string) $local['key'] );

		// Track the authoritative overlay so later attaches see it.
		$index['by_key'][ (string) $local['key'] ] = $local;
		$index['by_title'][ $title ] = $local;
		if ( $title === 'Post Details' ) {
			$registered_post_details_key = (string) $local['key'];
		}

	}

	// Resolve the active Post Details key without re-querying ACF (local groups
	// just registered may not appear in acf_get_field_groups() until later).
	$parent = $registered_post_details_key;
	if ( ! $parent && isset( $index['by_key'][ HECTV_ACF_POST_DETAILS_KEY ] ) ) {
		$parent = HECTV_ACF_POST_DETAILS_KEY;
	}
	if ( ! $parent && isset( $index['by_title']['Post Details']['key'] ) ) {
		$parent = (string) $index['by_title']['Post Details']['key'];
	}

	if ( ! $parent ) {
		// Export missing or unreadable — last-resort minimal group so Trending still works.
		$parent = 'group_hectv_post_controls';
		acf_add_local_field_group(
			array(
				'key'                   => $parent,
				'title'                 => 'HEC Post Controls',
				'fields'                => array(),
				'location'              => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						),
					),
				),
				'menu_order'            => 0,
				'position'              => 'normal',
				'style'                 => 'default',
				'label_placement'       => 'top',
				'instruction_placement' => 'label',
				'active'                => true,
				'show_in_rest'          => 0,
			)
		);
	}

	// The complete Post Details overlay already nests both Trending controls.
	// Only the last-resort fallback needs separately attached fields.
	if ( $registered_post_details_key === null ) {
		if ( ! hectv_cms_group_has_field( $parent, HECTV_META_IS_TRENDING ) ) {
			acf_add_local_field( hectv_cms_is_trending_field( $parent ) );
		}
		if ( ! hectv_cms_group_has_field( $parent, HECTV_META_TRENDING_ORDER ) ) {
			acf_add_local_field( hectv_cms_trending_order_field( $parent ) );
		}
	}
}

add_action( 'acf/init', 'hectv_cms_register_acf_groups' );

/**
 * Register core post meta for REST/admin tools that do not go through ACF.
 *
 * Covers legacy Post Details scalars plus the git-owned Trending controls so meta
 * remains readable even when ACF is offline.
 */
add_action(
	'init',
	static function () {
		$bool_args = array(
			'type'              => 'boolean',
			'single'            => true,
			'show_in_rest'      => true,
			'auth_callback'     => static function () {
				return current_user_can( 'edit_posts' );
			},
			'sanitize_callback' => static function ( $value ) {
				return (bool) $value;
			},
		);

		$string_args = array(
			'type'          => 'string',
			'single'        => true,
			'show_in_rest'  => true,
			'auth_callback' => static function () {
				return current_user_can( 'edit_posts' );
			},
		);

		$number_args = array(
			'type'          => 'number',
			'single'        => true,
			'show_in_rest'  => true,
			'auth_callback' => static function () {
				return current_user_can( 'edit_posts' );
			},
		);

		// Boolean flags.
		register_post_meta( 'post', HECTV_META_IS_TRENDING, $bool_args );
		register_post_meta( 'post', HECTV_META_IS_VIDEO, $bool_args );
		register_post_meta( 'post', HECTV_META_SHOW_PODCASTS, $bool_args );
		register_post_meta( 'post', HECTV_META_HIDE_PAGE_THUMBNAIL, $bool_args );

		// Text / URL media identifiers.
		register_post_meta( 'post', HECTV_META_YOUTUBE_ID, $string_args );
		register_post_meta( 'post', HECTV_META_VIMEO_ID, $string_args );
		register_post_meta( 'post', HECTV_META_EMBED_URL, $string_args );
		register_post_meta( 'post', 'broadcast_location', $string_args );
		register_post_meta( 'post', 'internal_id', $string_args );
		register_post_meta( 'post', 'duration', $string_args );

		// Image attachment IDs (ACF image fields store attachment IDs by default
		// when return_format is array at read time; raw meta is typically the ID).
		register_post_meta( 'post', HECTV_META_POST_HEADER, $number_args );
		register_post_meta( 'post', HECTV_META_POST_HERO, $number_args );
		register_post_meta( 'post', HECTV_META_VIDEO_IMAGE, $number_args );
		register_post_meta(
			'post',
			HECTV_META_TRENDING_ORDER,
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => true,
				'auth_callback'     => static function () {
					return current_user_can( 'edit_posts' );
				},
				'sanitize_callback' => static function ( $value ) {
					return max( 0, (int) $value );
				},
			)
		);

		// Poll interval / flag (export type is number).
		register_post_meta( 'post', HECTV_META_POLL_FOR_UPDATES, $number_args );
	}
);
