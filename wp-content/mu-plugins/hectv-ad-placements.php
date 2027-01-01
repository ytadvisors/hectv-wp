<?php
/**
 * HEC Media Advanced Ads headless placement contract (#2017, #3153, #3154).
 *
 * Implements the locked WPGraphQL contract (#3153 c36946):
 *   enum AdPlacementSlot { SIDEBAR_ABOVE_EDUCATORS HOMEPAGE_AFTER_VIDEOS POST_VIDEO_UNDER_HERO }
 *   type AdPlacement { slot: AdPlacementSlot! ad: AdCreative }
 *   type AdCreative { id: ID! imageUrl: String! imageWidth: Int imageHeight: Int alt: String! targetUrl: String! label: String impressionId: String }
 *   query adPlacements(slots: [AdPlacementSlot!]!): [AdPlacement!]!
 */

if (!defined('HECTV_AD_DISCLOSURE_META_KEY')) {
    define('HECTV_AD_DISCLOSURE_META_KEY', '_hec_ad_disclosure_label');
}

/**
 * Map GraphQL AdPlacementSlot enum values to Advanced Ads placement slugs.
 *
 * @return array<string, string>
 */
function hectv_ad_placement_slot_map()
{
    return [
        'SIDEBAR_ABOVE_EDUCATORS' => 'sidebar_above_educators',
        'HOMEPAGE_AFTER_VIDEOS'   => 'homepage_after_videos',
        'POST_VIDEO_UNDER_HERO'   => 'post_video_under_hero',
    ];
}

/**
 * Allowed client-approved disclosure labels (no default; #3153 c36946 Amendment 1).
 *
 * @return array<int, string>
 */
if (!defined('HECTV_AD_LABEL_NONE')) {
    define('HECTV_AD_LABEL_NONE', 'None');
}

function hectv_ad_allowed_labels()
{
    return ['Sponsored', 'Underwriter', 'Supported'];
}

function hectv_ad_selectable_labels()
{
    return array_merge(hectv_ad_allowed_labels(), [HECTV_AD_LABEL_NONE]);
}

/**
 * Validate an http/https URL (rejects javascript:, data:, relative, empty, etc.).
 *
 * @param mixed $url
 * @return string|null
 */
/**
 * Whether first-party headless ad tracking is explicitly enabled (defaults OFF; #3153 c36946 Amendment 5).
 *
 * @return bool
 */
function hectv_ad_tracking_enabled()
{
    if (defined('HECTV_AD_TRACKING_ENABLED') && HECTV_AD_TRACKING_ENABLED) {
        return true;
    }
    if (getenv('HECTV_AD_TRACKING_ENABLED') === '1') {
        return true;
    }
    if (function_exists('get_option') && get_option('hectv_ad_tracking_enabled') === '1') {
        return true;
    }
    return false;
}

/**
 * Issue a signed Advanced Ads Tracking 4.0 slot token encoded as "<adId>:<placementId>:<token>".
 * Returns null whenever tracking is disabled or the Tracking add-on is inactive.
 *
 * @param int $adId
 * @param int $placementId
 * @return string|null
 */
function hectv_build_ad_impression_id($adId, $placementId)
{
    if (!hectv_ad_tracking_enabled()) {
        return null;
    }
    $adId = (int) $adId;
    $placementId = max(0, (int) $placementId);
    if ($adId <= 0 || !class_exists('\\AdvancedAds\\Tracking\\Token') || !is_callable(['\\AdvancedAds\\Tracking\\Token', 'create'])) {
        return null;
    }
    try {
        $token = \AdvancedAds\Tracking\Token::create($adId, $placementId);
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_string($token) || trim($token) === '') {
        return null;
    }
    return $adId . ':' . $placementId . ':' . trim($token);
}

function hectv_ad_validate_http_url($url)
{
    if (!is_string($url)) {
        return null;
    }
    $trimmed = trim($url);
    if ($trimmed === '') {
        return null;
    }
    $parts = parse_url($trimmed);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
    $host = isset($parts['host']) ? trim((string) $parts['host']) : '';
    if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
        return null;
    }
    return $trimmed;
}

/**
 * Normalize and validate a raw ad creative payload against #3153 c36946 amendments 1-5.
 * Returns null (never throws) when any required field is missing or invalid.
 *
 * @param array<string, mixed>|null $raw
 * @return array<string, mixed>|null
 */
function hectv_normalize_ad_creative($raw)
{
    if (!is_array($raw)) {
        return null;
    }
    if (isset($raw['status']) && $raw['status'] !== 'publish') {
        return null;
    }
    if (!empty($raw['expired'])) {
        return null;
    }

    $id = isset($raw['id']) ? trim((string) $raw['id']) : '';
    $imageUrl = hectv_ad_validate_http_url($raw['imageUrl'] ?? null);
    $targetUrl = hectv_ad_validate_http_url($raw['targetUrl'] ?? null);
    $alt = isset($raw['alt']) && is_string($raw['alt']) ? trim($raw['alt']) : '';
    $rawLabel = isset($raw['label']) && is_string($raw['label']) ? trim($raw['label']) : '';

    if ($id === '' || $imageUrl === null || $targetUrl === null || $alt === '') {
        return null;
    }
    if ($rawLabel === HECTV_AD_LABEL_NONE) {
        $label = null;
    } elseif (in_array($rawLabel, hectv_ad_allowed_labels(), true)) {
        $label = $rawLabel;
    } else {
        return null;
    }

    $width = isset($raw['imageWidth']) && is_numeric($raw['imageWidth']) && (int) $raw['imageWidth'] > 0
        ? (int) $raw['imageWidth']
        : null;
    $height = isset($raw['imageHeight']) && is_numeric($raw['imageHeight']) && (int) $raw['imageHeight'] > 0
        ? (int) $raw['imageHeight']
        : null;

    // Tracking stays disabled (impressionId = null) until Tracking add-on is active and Phillip approves (#3153 c36946 Amendment 5).
    $trackingEnabled = !empty($raw['trackingEnabled']);
    $impressionId = null;
    if ($trackingEnabled && isset($raw['impressionId']) && is_string($raw['impressionId']) && trim($raw['impressionId']) !== '') {
        $impressionId = trim($raw['impressionId']);
    }

    return [
        'id'           => $id,
        'imageUrl'     => $imageUrl,
        'imageWidth'   => $width,
        'imageHeight'  => $height,
        'alt'          => $alt,
        'targetUrl'    => $targetUrl,
        'label'        => $label,
        'impressionId' => $impressionId,
    ];
}

/**
 * Resolve one or more requested AdPlacementSlot values using a fetcher callback.
 * Always returns one row per requested slot; empty or invalid slots return ad: null.
 *
 * @param array<int, string> $slots
 * @param callable|null      $fetcher fn(string $slotEnum, string $placementSlug): ?array
 * @return array<int, array<string, mixed>>
 */
function hectv_resolve_ad_placements($slots, $fetcher = null)
{
    if (!is_array($slots)) {
        return [];
    }
    $map = hectv_ad_placement_slot_map();
    $resolveOne = is_callable($fetcher) ? $fetcher : 'hectv_fetch_advanced_ads_creative_for_slot';
    $rows = [];

    foreach ($slots as $slot) {
        if (!is_string($slot) || !isset($map[$slot])) {
            continue;
        }
        $slug = $map[$slot];
        $creative = null;
        try {
            $raw = call_user_func($resolveOne, $slot, $slug);
            $creative = hectv_normalize_ad_creative($raw);
        } catch (\Throwable $e) {
            $creative = null;
        }
        $rows[] = [
            'slot' => $slot,
            'ad'   => $creative,
        ];
    }

    return $rows;
}

/**
 * Read a single live Advanced Ads 2.x placement by slug and extract one AdCreative candidate.
 * Supports direct ad assignments and group assignments (returns one active ad per Amendment 4).
 *
 * @param string $slot
 * @param string $slug
 * @return array<string, mixed>|null
 */
function hectv_fetch_advanced_ads_creative_for_slot($slot, $slug)
{
    if (!function_exists('wp_advads_get_placement')) {
        return null;
    }

    $placement = wp_advads_get_placement($slug);
    if (!$placement || !is_object($placement)) {
        return null;
    }
    if (method_exists($placement, 'get_status') && $placement->get_status() !== 'publish') {
        return null;
    }
    if (!method_exists($placement, 'get_item_object')) {
        return null;
    }

    $item = $placement->get_item_object();
    if (!$item || !is_object($item)) {
        return null;
    }

    // If placement points to a group, select the first active non-expired ad (Amendment 4: one ad per slot).
    $ad = $item;
    if (method_exists($item, 'get_ads')) {
        $ad = null;
        $candidates = $item->get_ads();
        if (is_array($candidates)) {
            foreach ($candidates as $candidate) {
                if (is_object($candidate) && method_exists($candidate, 'get_status') && $candidate->get_status() === 'publish') {
                    if (!method_exists($candidate, 'is_expired') || !$candidate->is_expired()) {
                        $ad = $candidate;
                        break;
                    }
                }
            }
        }
    }

    if (!$ad || !is_object($ad) || !method_exists($ad, 'get_id')) {
        return null;
    }

    $adId = (int) $ad->get_id();
    if ($adId <= 0) {
        return null;
    }

    $status = method_exists($ad, 'get_status') ? (string) $ad->get_status() : 'draft';
    $expired = method_exists($ad, 'is_expired') ? (bool) $ad->is_expired() : false;
    $imageId = method_exists($ad, 'get_image_id') ? (int) $ad->get_image_id() : 0;
    $imageUrl = '';
    $imageWidth = method_exists($ad, 'get_width') ? (int) $ad->get_width() : 0;
    $imageHeight = method_exists($ad, 'get_height') ? (int) $ad->get_height() : 0;

    if ($imageId > 0 && function_exists('wp_get_attachment_image_src')) {
        $src = wp_get_attachment_image_src($imageId, 'full');
        if (is_array($src) && !empty($src[0])) {
            $imageUrl = (string) $src[0];
            if ($imageWidth <= 0 && !empty($src[1])) {
                $imageWidth = (int) $src[1];
            }
            if ($imageHeight <= 0 && !empty($src[2])) {
                $imageHeight = (int) $src[2];
            }
        }
    }

    $alt = '';
    if (method_exists($ad, 'get_image_alt')) {
        $alt = trim((string) $ad->get_image_alt());
    }
    if ($alt === '' && $imageId > 0 && function_exists('get_post_meta')) {
        $alt = trim((string) get_post_meta($imageId, '_wp_attachment_image_alt', true));
    }

    $targetUrl = method_exists($ad, 'get_url') ? trim((string) $ad->get_url()) : '';
    $label = function_exists('get_post_meta')
        ? trim((string) get_post_meta($adId, HECTV_AD_DISCLOSURE_META_KEY, true))
        : '';

    return [
        'id'              => 'ad-' . $adId,
        'status'          => $status,
        'expired'         => $expired,
        'imageUrl'        => $imageUrl,
        'imageWidth'      => $imageWidth > 0 ? $imageWidth : null,
        'imageHeight'     => $imageHeight > 0 ? $imageHeight : null,
        'alt'             => $alt,
        'targetUrl'       => $targetUrl,
        'label'           => $label,
        'trackingEnabled' => hectv_ad_tracking_enabled(),
        'impressionId'    => hectv_build_ad_impression_id(
            $adId,
            method_exists($placement, 'get_id') ? (int) $placement->get_id() : 0
        ),
    ];
}

/**
 * Register WPGraphQL types and RootQuery.adPlacements(slots).
 */
function hectv_register_ad_placements_graphql()
{
    if (
        !function_exists('register_graphql_enum_type') ||
        !function_exists('register_graphql_object_type') ||
        !function_exists('register_graphql_field')
    ) {
        return;
    }

    register_graphql_enum_type('AdPlacementSlot', [
        'description' => 'Named HEC Media advertising placement slots.',
        'values'      => [
            'SIDEBAR_ABOVE_EDUCATORS' => [
                'value'       => 'SIDEBAR_ABOVE_EDUCATORS',
                'description' => 'Top of right-hand sidebar, above For Educators.',
            ],
            'HOMEPAGE_AFTER_VIDEOS' => [
                'value'       => 'HOMEPAGE_AFTER_VIDEOS',
                'description' => 'Homepage slot after the three videos across.',
            ],
            'POST_VIDEO_UNDER_HERO' => [
                'value'       => 'POST_VIDEO_UNDER_HERO',
                'description' => 'Blog or video page slot directly under the top video/image.',
            ],
        ],
    ]);

    register_graphql_object_type('AdCreative', [
        'description' => 'Validated advertising creative ready for headless rendering.',
        'fields'      => [
            'id' => [
                'type' => ['non_null' => 'ID'],
            ],
            'imageUrl' => [
                'type' => ['non_null' => 'String'],
            ],
            'imageWidth' => [
                'type' => 'Int',
            ],
            'imageHeight' => [
                'type' => 'Int',
            ],
            'alt' => [
                'type' => ['non_null' => 'String'],
            ],
            'targetUrl' => [
                'type' => ['non_null' => 'String'],
            ],
            'label' => [
                'type' => 'String',
                'description' => 'Disclosure label (Sponsored, Underwriter, Supported), or null when explicitly set to None in WordPress.',
            ],
            'impressionId' => [
                'type' => 'String',
            ],
        ],
    ]);

    register_graphql_object_type('AdPlacement', [
        'description' => 'One requested ad placement slot and its optional active creative.',
        'fields'      => [
            'slot' => [
                'type' => ['non_null' => 'AdPlacementSlot'],
            ],
            'ad' => [
                'type' => 'AdCreative',
            ],
        ],
    ]);

    register_graphql_field('RootQuery', 'adPlacements', [
        'type'        => ['non_null' => ['list_of' => ['non_null' => 'AdPlacement']]],
        'description' => 'Resolve one active ad creative per requested HEC Media placement slot.',
        'args'        => [
            'slots' => [
                'type' => ['non_null' => ['list_of' => ['non_null' => 'AdPlacementSlot']]],
            ],
        ],
        'resolve'     => function ($root, $args) {
            return hectv_resolve_ad_placements($args['slots'] ?? []);
        },
    ]);
}

/**
 * WordPress admin meta box on Advanced Ads edit screen so HEC editors pick the required
 * disclosure label (Sponsored / Underwriter / Supported) with no automatic default.
 */
function hectv_register_ad_disclosure_meta_box()
{
    if (!function_exists('add_meta_box')) {
        return;
    }
    add_meta_box(
        'hectv_ad_disclosure_label',
        'HEC Disclosure Label (Required for Display)',
        'hectv_render_ad_disclosure_meta_box',
        'advanced_ads',
        'side',
        'high'
    );
}

function hectv_render_ad_disclosure_meta_box($post)
{
    if (function_exists('wp_nonce_field')) {
        wp_nonce_field('hectv_ad_disclosure_save', 'hectv_ad_disclosure_nonce');
    }
    $current = function_exists('get_post_meta')
        ? (string) get_post_meta($post->ID, HECTV_AD_DISCLOSURE_META_KEY, true)
        : '';
    echo '<p><label for="hectv_ad_disclosure_select">Select disclosure label (ad stays hidden until chosen):</label></p>';
    echo '<select id="hectv_ad_disclosure_select" name="hectv_ad_disclosure_label" style="width:100%;">';
    echo '<option value="">— Select label (required) —</option>';
    foreach (hectv_ad_selectable_labels() as $label) {
        $selected = ($current === $label) ? ' selected="selected"' : '';
        $display = ($label === HECTV_AD_LABEL_NONE)
            ? 'None (no external label above ad)'
            : $label;
        echo '<option value="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"' . $selected . '>'
            . htmlspecialchars($display, ENT_QUOTES, 'UTF-8') . '</option>';
    }
    echo '</select>';
    echo '<p class="description" style="margin-top:6px;">Recommended: keep a visible disclosure label for paid sponsorships (FTC &amp; public-media best practice). Choose None only for house promos or when disclosure is inside the banner artwork.</p>';
}

function hectv_save_ad_disclosure_meta_box($postId)
{
    if (!isset($_POST['hectv_ad_disclosure_nonce']) || !function_exists('wp_verify_nonce')) {
        return;
    }
    if (!wp_verify_nonce($_POST['hectv_ad_disclosure_nonce'], 'hectv_ad_disclosure_save')) {
        return;
    }
    if (function_exists('current_user_can') && !current_user_can('edit_post', $postId)) {
        return;
    }
    $val = isset($_POST['hectv_ad_disclosure_label']) ? trim((string) $_POST['hectv_ad_disclosure_label']) : '';
    if (in_array($val, hectv_ad_selectable_labels(), true)) {
        update_post_meta($postId, HECTV_AD_DISCLOSURE_META_KEY, $val);
    } else {
        delete_post_meta($postId, HECTV_AD_DISCLOSURE_META_KEY);
    }
}

if (function_exists('add_action')) {
    add_action('graphql_register_types', 'hectv_register_ad_placements_graphql');
    add_action('add_meta_boxes', 'hectv_register_ad_disclosure_meta_box');
    add_action('save_post_advanced_ads', 'hectv_save_ad_disclosure_meta_box');
}
/**
 * Global and per-post blog/video ad placement & disable controls (#2017, #3153).
 *
 * Global option: `hectv_ad_blog_placement_defaults` => ['unit' => 'percent'|'inches', 'value' => float]
 * Per-post meta:
 *   - `_hec_ad_disable_post`    ('1'|'0')  — HEC-owned disable flag (defensively honors Advanced Ads `_advads_ad_settings['disable_ads']` read-only)
 *   - `_hec_ad_disable_sidebar` ('1'|'0')  — optional per-post sidebar suppression
 *   - `_hec_ad_position_mode`   ('default'|'custom')
 *   - `_hec_ad_position_unit`   ('percent'|'inches')
 *   - `_hec_ad_position_value`  (numeric string)
 */
if (!defined('HECTV_AD_BLOG_DEFAULTS_OPTION')) {
    define('HECTV_AD_BLOG_DEFAULTS_OPTION', 'hectv_ad_blog_placement_defaults');
}
if (!defined('HECTV_AD_META_DISABLE_POST')) {
    define('HECTV_AD_META_DISABLE_POST', '_hec_ad_disable_post');
}
if (!defined('HECTV_AD_META_DISABLE_SIDEBAR')) {
    define('HECTV_AD_META_DISABLE_SIDEBAR', '_hec_ad_disable_sidebar');
}
if (!defined('HECTV_AD_META_POS_MODE')) {
    define('HECTV_AD_META_POS_MODE', '_hec_ad_position_mode');
}
if (!defined('HECTV_AD_META_POS_UNIT')) {
    define('HECTV_AD_META_POS_UNIT', '_hec_ad_position_unit');
}
if (!defined('HECTV_AD_META_POS_VALUE')) {
    define('HECTV_AD_META_POS_VALUE', '_hec_ad_position_value');
}

/**
 * Normalize unit ('percent' | 'inches') and clamp value into safe bounds.
 *
 * @param mixed $unit
 * @param mixed $value
 * @return array{unit: string, value: float}
 */
function hectv_ad_normalize_position($unit, $value)
{
    if ($unit !== 'percent' && $unit !== 'inches') {
        return ['unit' => 'percent', 'value' => 33.0];
    }
    $normUnit = $unit;
    if (!is_numeric($value)) {
        $normValue = ($normUnit === 'inches') ? 2.0 : 33.0;
    } else {
        $f = (float) $value;
        if ($normUnit === 'inches') {
            $normValue = round(max(0.0, min(12.0, $f)) * 2.0) / 2.0;
        } else {
            $normValue = (float) round(max(0.0, min(100.0, $f)));
        }
    }
    return [
        'unit'  => $normUnit,
        'value' => $normValue,
    ];
}

/**
 * Read global blog ad placement defaults (defaults to 33% down).
 *
 * @return array{unit: string, value: float}
 */
function hectv_ad_get_global_blog_placement()
{
    $saved = function_exists('get_option') ? get_option(HECTV_AD_BLOG_DEFAULTS_OPTION, null) : null;
    if (!is_array($saved)) {
        return ['unit' => 'percent', 'value' => 33.0];
    }
    return hectv_ad_normalize_position($saved['unit'] ?? 'percent', $saved['value'] ?? 33.0);
}

/**
 * Pure resolver for effective post ad settings from raw global + per-post values.
 *
 * @param array<string, mixed>      $globalDefaults
 * @param array<string, mixed>|null $postMeta
 * @return array<string, mixed>
 */
function hectv_ad_resolve_post_settings_from_raw($globalDefaults, $postMeta = null)
{
    $global = hectv_ad_normalize_position(
        is_array($globalDefaults) ? ($globalDefaults['unit'] ?? 'percent') : 'percent',
        is_array($globalDefaults) ? ($globalDefaults['value'] ?? 33.0) : 33.0
    );

    if (!is_array($postMeta)) {
        return [
            'disablePostAd'    => false,
            'disableSidebarAd' => false,
            'positionMode'     => 'default',
            'positionUnit'     => $global['unit'],
            'positionValue'    => $global['value'],
        ];
    }

    $advadsDisable = false;
    if (isset($postMeta['_advads_ad_settings']) && is_array($postMeta['_advads_ad_settings'])) {
        $advadsDisable = !empty($postMeta['_advads_ad_settings']['disable_ads']);
    }
    $hecDisablePost = !empty($postMeta[HECTV_AD_META_DISABLE_POST]) && $postMeta[HECTV_AD_META_DISABLE_POST] !== '0';
    $disableSidebar = !empty($postMeta[HECTV_AD_META_DISABLE_SIDEBAR]) && $postMeta[HECTV_AD_META_DISABLE_SIDEBAR] !== '0';

    $mode = (($postMeta[HECTV_AD_META_POS_MODE] ?? 'default') === 'custom') ? 'custom' : 'default';
    if ($mode === 'custom') {
        $effective = hectv_ad_normalize_position(
            $postMeta[HECTV_AD_META_POS_UNIT] ?? $global['unit'],
            $postMeta[HECTV_AD_META_POS_VALUE] ?? $global['value']
        );
    } else {
        $effective = $global;
    }

    return [
        'disablePostAd'    => ($advadsDisable || $hecDisablePost),
        'disableSidebarAd' => $disableSidebar,
        'positionMode'     => $mode,
        'positionUnit'     => $effective['unit'],
        'positionValue'    => $effective['value'],
    ];
}

/**
 * Resolve effective ad settings for a WordPress post by slug (or global defaults if slug not found).
 *
 * @param string|null $slug
 * @return array<string, mixed>
 */
function hectv_ad_resolve_post_settings_by_slug($slug = null)
{
    $global = hectv_ad_get_global_blog_placement();
    $cleanSlug = is_string($slug) ? trim($slug) : '';
    if ($cleanSlug === '' || !function_exists('get_page_by_path')) {
        return hectv_ad_resolve_post_settings_from_raw($global, null);
    }

    $post = get_page_by_path($cleanSlug, OBJECT, ['post', 'video', 'livevideos']);
    if (!$post || !isset($post->ID)) {
        return hectv_ad_resolve_post_settings_from_raw($global, null);
    }

    $pid = (int) $post->ID;
    $advads = get_post_meta($pid, '_advads_ad_settings', true);
    $meta = [
        '_advads_ad_settings'         => is_array($advads) ? $advads : [],
        HECTV_AD_META_DISABLE_POST    => get_post_meta($pid, HECTV_AD_META_DISABLE_POST, true),
        HECTV_AD_META_DISABLE_SIDEBAR => get_post_meta($pid, HECTV_AD_META_DISABLE_SIDEBAR, true),
        HECTV_AD_META_POS_MODE        => get_post_meta($pid, HECTV_AD_META_POS_MODE, true),
        HECTV_AD_META_POS_UNIT        => get_post_meta($pid, HECTV_AD_META_POS_UNIT, true),
        HECTV_AD_META_POS_VALUE       => get_post_meta($pid, HECTV_AD_META_POS_VALUE, true),
    ];

    return hectv_ad_resolve_post_settings_from_raw($global, $meta);
}

/**
 * Register WPGraphQL type + RootQuery.postAdSettings(slug).
 */
function hectv_register_post_ad_settings_graphql()
{
    if (!function_exists('register_graphql_object_type') || !function_exists('register_graphql_field')) {
        return;
    }

    register_graphql_object_type('PostAdSettings', [
        'description' => 'Global default and per-post ad placement & disable settings for HEC Media blogs and videos.',
        'fields'      => [
            'disablePostAd' => [
                'type'        => ['non_null' => 'Boolean'],
                'description' => 'True when in-post / under-video ad is disabled on this post.',
            ],
            'disableSidebarAd' => [
                'type'        => ['non_null' => 'Boolean'],
                'description' => 'True when the right-hand sidebar ad is also hidden on this post.',
            ],
            'positionMode' => [
                'type'        => ['non_null' => 'String'],
                'description' => 'Either "default" (global blog default) or "custom" (per-post override).',
            ],
            'positionUnit' => [
                'type'        => ['non_null' => 'String'],
                'description' => 'Effective blog ad placement unit: "percent" or "inches".',
            ],
            'positionValue' => [
                'type'        => ['non_null' => 'Float'],
                'description' => 'Effective blog ad placement value (0-100 for percent, 0-12 for inches).',
            ],
        ],
    ]);

    register_graphql_field('RootQuery', 'postAdSettings', [
        'type'        => ['non_null' => 'PostAdSettings'],
        'description' => 'Resolve global default and per-post ad placement / disable settings by post slug.',
        'args'        => [
            'slug' => [
                'type'        => 'String',
                'description' => 'Optional post slug; falls back to global blog ad defaults if omitted or not found.',
            ],
        ],
        'resolve'     => function ($root, $args) {
            return hectv_ad_resolve_post_settings_by_slug($args['slug'] ?? null);
        },
    ]);
}

/**
 * Admin Settings page: Settings -> HEC Ad Placement (global default slider for blog posts).
 */
function hectv_register_ad_placement_settings_page()
{
    if (!function_exists('add_options_page')) {
        return;
    }
    add_options_page(
        'HEC Ad Placement Defaults',
        'HEC Ad Placement',
        'manage_options',
        'hec-ad-placement',
        'hectv_render_ad_placement_settings_page'
    );
}

function hectv_render_ad_placement_settings_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $savedNotice = false;
    if (
        isset($_POST['hectv_ad_global_nonce']) &&
        wp_verify_nonce($_POST['hectv_ad_global_nonce'], 'hectv_ad_global_save')
    ) {
        $norm = hectv_ad_normalize_position(
            $_POST['hectv_ad_global_unit'] ?? 'percent',
            $_POST['hectv_ad_global_value'] ?? 33
        );
        update_option(HECTV_AD_BLOG_DEFAULTS_OPTION, $norm);
        $savedNotice = true;
    }
    $current = hectv_ad_get_global_blog_placement();
    $isInches = ($current['unit'] === 'inches');
    $max = $isInches ? '12' : '100';
    $step = $isInches ? '0.5' : '1';
    $unitLabel = $isInches ? 'in' : '%';
    ?>
    <div class="wrap">
        <h1>HEC Blog Ad Placement — Global Default</h1>
        <?php if ($savedNotice) : ?>
            <div class="notice notice-success is-dismissible"><p>Global blog ad placement saved.</p></div>
        <?php endif; ?>
        <p>Sets the default placement for ads on all <strong>Blog posts</strong> (video posts always display the ad directly under the video box). Editors can override this or turn ads off on any individual post.</p>
        <form method="post" style="max-width:620px;background:#fff;padding:20px;border:1px solid #ccd0d4;border-radius:4px;">
            <?php wp_nonce_field('hectv_ad_global_save', 'hectv_ad_global_nonce'); ?>
            <p><strong>Measurement Unit</strong></p>
            <p>
                <label style="margin-right:18px;">
                    <input type="radio" name="hectv_ad_global_unit" value="percent" <?php checked(!$isInches); ?> />
                    Percentage of article (<code>%</code>)
                </label>
                <label>
                    <input type="radio" name="hectv_ad_global_unit" value="inches" <?php checked($isInches); ?> />
                    Distance from top of article (<code>inches</code>)
                </label>
            </p>
            <p style="margin-top:16px;">
                <strong>Default Position: <span id="hec-global-val-label"><?php echo esc_html($current['value'] . $unitLabel); ?></span></strong>
            </p>
            <div style="display:flex;align-items:center;gap:12px;">
                <input type="range" id="hec-global-slider" min="0" max="<?php echo esc_attr($max); ?>" step="<?php echo esc_attr($step); ?>" value="<?php echo esc_attr($current['value']); ?>" style="flex:1;" />
                <input type="number" id="hec-global-number" name="hectv_ad_global_value" min="0" max="<?php echo esc_attr($max); ?>" step="<?php echo esc_attr($step); ?>" value="<?php echo esc_attr($current['value']); ?>" style="width:80px;" />
                <span id="hec-global-unit-suffix"><?php echo esc_html($unitLabel); ?></span>
            </div>
            <p class="description" id="hec-global-hint" style="margin-top:8px;"></p>
            <p style="margin-top:16px;">
                <button type="submit" class="button button-primary">Save Global Default</button>
            </p>
        </form>
        <script>
        (function(){
            var radios = document.querySelectorAll('input[name="hectv_ad_global_unit"]');
            var slider = document.getElementById('hec-global-slider');
            var num = document.getElementById('hec-global-number');
            var lbl = document.getElementById('hec-global-val-label');
            var suf = document.getElementById('hec-global-unit-suffix');
            var hint = document.getElementById('hec-global-hint');
            function getUnit(){ var c = document.querySelector('input[name="hectv_ad_global_unit"]:checked'); return c ? c.value : 'percent'; }
            function syncUI(val){
                var u = getUnit();
                var suffix = u === 'inches' ? ' in' : '%';
                slider.value = val; num.value = val;
                lbl.textContent = val + suffix; suf.textContent = suffix.trim();
                hint.textContent = u === 'inches'
                    ? 'Places the ad cleanly between paragraphs after about ' + val + ' inch(es) (~' + Math.round(val * 96) + 'px) of article content.'
                    : 'Places the ad cleanly between paragraphs about ' + val + '% of the way down the blog post.';
            }
            radios.forEach(function(r){ r.addEventListener('change', function(){
                var isIn = getUnit() === 'inches';
                slider.max = isIn ? '12' : '100'; num.max = slider.max;
                slider.step = isIn ? '0.5' : '1'; num.step = slider.step;
                syncUI(isIn ? 2 : 33);
            });});
            slider.addEventListener('input', function(){ syncUI(slider.value); });
            num.addEventListener('input', function(){ syncUI(num.value); });
            syncUI(num.value);
        })();
        </script>
    </div>
    <?php
}

/**
 * Per-post sidebar meta box on Posts: Disable ad + customizable Blog Ad Placement slider (% or inches).
 */
function hectv_register_post_ad_placement_meta_box()
{
    if (!function_exists('add_meta_box')) {
        return;
    }
    add_meta_box(
        'hectv_post_ad_placement',
        'HEC Ad Placement',
        'hectv_render_post_ad_placement_meta_box',
        'post',
        'side',
        'high'
    );
}

function hectv_render_post_ad_placement_meta_box($post)
{
    wp_nonce_field('hectv_post_ad_placement_save', 'hectv_post_ad_placement_nonce');
    $global = hectv_ad_get_global_blog_placement();
    $globalLabel = $global['value'] . ($global['unit'] === 'inches' ? ' in' : '%');

    $advads = get_post_meta($post->ID, '_advads_ad_settings', true);
    $advadsOff = is_array($advads) && !empty($advads['disable_ads']);
    $hecOff = get_post_meta($post->ID, HECTV_AD_META_DISABLE_POST, true) === '1';
    $disableSidebar = get_post_meta($post->ID, HECTV_AD_META_DISABLE_SIDEBAR, true) === '1';

    $mode = get_post_meta($post->ID, HECTV_AD_META_POS_MODE, true);
    $mode = ($mode === 'custom') ? 'custom' : 'default';
    $unit = get_post_meta($post->ID, HECTV_AD_META_POS_UNIT, true);
    $val = get_post_meta($post->ID, HECTV_AD_META_POS_VALUE, true);
    $norm = hectv_ad_normalize_position($unit ?: $global['unit'], $val !== '' ? $val : $global['value']);
    $isInches = ($norm['unit'] === 'inches');
    $max = $isInches ? '12' : '100';
    $step = $isInches ? '0.5' : '1';
    $settingsUrl = function_exists('admin_url') ? admin_url('options-general.php?page=hec-ad-placement') : '';
    ?>
    <div id="hec-post-ad-box" style="font-size:12px;">
        <p style="margin:0 0 8px;">
            <label>
                <input type="checkbox" name="hectv_ad_disable_post" value="1" <?php checked($hecOff); ?> />
                <strong>Hide in-post / under-video ad</strong>
            </label>
        </p>
        <?php if ($advadsOff) : ?>
            <p class="description" style="margin:0 0 8px;font-size:11px;">Ads are also turned off for this post in Advanced Ads.</p>
        <?php endif; ?>
        <p style="margin:0 0 12px;">
            <label>
                <input type="checkbox" name="hectv_ad_disable_sidebar" value="1" <?php checked($disableSidebar); ?> />
                Also hide sidebar ad on this post
            </label>
        </p>
        <hr style="margin:8px 0;" />
        <p style="margin:0 0 6px;"><strong>Blog Ad Position</strong> <span style="color:#666;">(blogs only; videos stay under player)</span></p>
        <p style="margin:0 0 4px;">
            <label>
                <input type="radio" name="hectv_ad_pos_mode" value="default" <?php checked($mode === 'default'); ?> />
                Use global default (<?php echo esc_html($globalLabel); ?>)
            </label>
        </p>
        <p style="margin:0 0 8px;">
            <label>
                <input type="radio" name="hectv_ad_pos_mode" value="custom" <?php checked($mode === 'custom'); ?> />
                Custom position for this post
            </label>
        </p>
        <div id="hec-post-custom-controls" style="<?php echo $mode === 'custom' ? '' : 'display:none;'; ?>padding:8px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:3px;">
            <p style="margin:0 0 6px;">
                <label style="margin-right:12px;">
                    <input type="radio" name="hectv_ad_pos_unit" value="percent" <?php checked(!$isInches); ?> />
                    Percent (%)
                </label>
                <label>
                    <input type="radio" name="hectv_ad_pos_unit" value="inches" <?php checked($isInches); ?> />
                    Inches (in)
                </label>
            </p>
            <div style="display:flex;align-items:center;gap:6px;">
                <input type="range" id="hec-post-slider" min="0" max="<?php echo esc_attr($max); ?>" step="<?php echo esc_attr($step); ?>" value="<?php echo esc_attr($norm['value']); ?>" style="flex:1;min-width:0;" />
                <input type="number" id="hec-post-number" name="hectv_ad_pos_value" min="0" max="<?php echo esc_attr($max); ?>" step="<?php echo esc_attr($step); ?>" value="<?php echo esc_attr($norm['value']); ?>" style="width:58px;" />
                <span id="hec-post-unit-suffix"><?php echo esc_html($isInches ? 'in' : '%'); ?></span>
            </div>
            <p class="description" id="hec-post-hint" style="margin:6px 0 0;font-size:11px;"></p>
        </div>
        <p class="description" style="margin:8px 0 0;font-size:11px;">
            Tip: Type <code>[hec_ad]</code> on its own line in a blog post to pin the ad to that exact spot.
            <?php if ($settingsUrl) : ?>
                <br /><a href="<?php echo esc_url($settingsUrl); ?>">Edit global default</a>
            <?php endif; ?>
        </p>
    </div>
    <script>
    (function(){
        var box = document.getElementById('hec-post-ad-box');
        if (!box) return;
        var modeRadios = box.querySelectorAll('input[name="hectv_ad_pos_mode"]');
        var unitRadios = box.querySelectorAll('input[name="hectv_ad_pos_unit"]');
        var wrap = document.getElementById('hec-post-custom-controls');
        var slider = document.getElementById('hec-post-slider');
        var num = document.getElementById('hec-post-number');
        var suf = document.getElementById('hec-post-unit-suffix');
        var hint = document.getElementById('hec-post-hint');
        function getUnit(){ var c = box.querySelector('input[name="hectv_ad_pos_unit"]:checked'); return c ? c.value : 'percent'; }
        function syncMode(){
            var c = box.querySelector('input[name="hectv_ad_pos_mode"]:checked');
            wrap.style.display = (c && c.value === 'custom') ? '' : 'none';
        }
        function syncVal(v){
            var u = getUnit();
            slider.value = v; num.value = v;
            suf.textContent = u === 'inches' ? 'in' : '%';
            hint.textContent = u === 'inches'
                ? 'Snaps between paragraphs after ~' + v + ' in (~' + Math.round(v * 96) + 'px).'
                : 'Snaps between paragraphs ~' + v + '% down the blog post.';
        }
        modeRadios.forEach(function(r){ r.addEventListener('change', syncMode); });
        unitRadios.forEach(function(r){ r.addEventListener('change', function(){
            var isIn = getUnit() === 'inches';
            slider.max = isIn ? '12' : '100'; num.max = slider.max;
            slider.step = isIn ? '0.5' : '1'; num.step = slider.step;
            syncVal(isIn ? 2 : 33);
        });});
        slider.addEventListener('input', function(){ syncVal(slider.value); });
        num.addEventListener('input', function(){ syncVal(num.value); });
        syncMode(); syncVal(num.value);
    })();
    </script>
    <?php
}

function hectv_save_post_ad_placement_meta_box($postId)
{
    if (!isset($_POST['hectv_post_ad_placement_nonce']) || !function_exists('wp_verify_nonce')) {
        return;
    }
    if (!wp_verify_nonce($_POST['hectv_post_ad_placement_nonce'], 'hectv_post_ad_placement_save')) {
        return;
    }
    if (function_exists('current_user_can') && !current_user_can('edit_post', $postId)) {
        return;
    }

    $disablePost = !empty($_POST['hectv_ad_disable_post']) ? '1' : '0';
    $disableSidebar = !empty($_POST['hectv_ad_disable_sidebar']) ? '1' : '0';
    update_post_meta($postId, HECTV_AD_META_DISABLE_POST, $disablePost);
    update_post_meta($postId, HECTV_AD_META_DISABLE_SIDEBAR, $disableSidebar);

    // Intentionally do NOT write to Advanced Ads private `_advads_ad_settings` meta so future
    // plugin updates or custom formats are never clobbered. Readers defensively honor EITHER
    // `_hec_ad_disable_post` OR an array `_advads_ad_settings['disable_ads']`.

    $mode = (isset($_POST['hectv_ad_pos_mode']) && $_POST['hectv_ad_pos_mode'] === 'custom') ? 'custom' : 'default';
    update_post_meta($postId, HECTV_AD_META_POS_MODE, $mode);

    $norm = hectv_ad_normalize_position(
        $_POST['hectv_ad_pos_unit'] ?? 'percent',
        $_POST['hectv_ad_pos_value'] ?? 33
    );
    update_post_meta($postId, HECTV_AD_META_POS_UNIT, $norm['unit']);
    update_post_meta($postId, HECTV_AD_META_POS_VALUE, (string) $norm['value']);
}

if (function_exists('add_action')) {
    add_action('graphql_register_types', 'hectv_register_post_ad_settings_graphql');
    add_action('admin_menu', 'hectv_register_ad_placement_settings_page');
    add_action('add_meta_boxes', 'hectv_register_post_ad_placement_meta_box');
    add_action('save_post_post', 'hectv_save_post_ad_placement_meta_box', 20);
}
