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
if (!defined('HECTV_AD_NONE_CONFIRMED_META_KEY')) {
    define('HECTV_AD_NONE_CONFIRMED_META_KEY', '_hec_ad_none_confirmed');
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
        // None is served only after the editor ticks the confirmation (#3153 c38622).
        if (($raw['noneConfirmed'] ?? false) !== true) {
            return null;
        }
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
        'noneConfirmed'   => function_exists('get_post_meta')
            && (string) get_post_meta($adId, HECTV_AD_NONE_CONFIRMED_META_KEY, true) === '1',
        'trackingEnabled' => false,
        'impressionId'    => null,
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
    $confirmed = $current === HECTV_AD_LABEL_NONE
        && function_exists('get_post_meta')
        && (string) get_post_meta($post->ID, HECTV_AD_NONE_CONFIRMED_META_KEY, true) === '1';
    echo '<p style="margin-top:6px;">Required if you choose None (the ad stays hidden without it):<br>'
        . '<label><input type="checkbox" name="hectv_ad_none_confirmed" value="1"' . ($confirmed ? ' checked="checked"' : '') . '> '
        . 'This is an unpaid HEC house promo, or the banner itself says Advertisement or Sponsored.</label></p>';
    echo '<p class="description" style="margin-top:6px;">Ads should be clearly identifiable as ads. Keep a visible label for paid sponsorships. Choose None only for house promos, or when the banner itself says Advertisement or Sponsored.</p>';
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
    $confirmed = $val === HECTV_AD_LABEL_NONE
        && isset($_POST['hectv_ad_none_confirmed'])
        && $_POST['hectv_ad_none_confirmed'] === '1';
    if ($confirmed) {
        update_post_meta($postId, HECTV_AD_NONE_CONFIRMED_META_KEY, '1');
    } else {
        delete_post_meta($postId, HECTV_AD_NONE_CONFIRMED_META_KEY);
    }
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
