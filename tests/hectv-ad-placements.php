<?php
declare(strict_types=1);

require_once __DIR__ . '/../wp-content/mu-plugins/hectv-ad-placements.php';

function assert_eq($actual, $expected, string $label): void {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$label}\nExpected: " . json_encode($expected) . "\nActual:   " . json_encode($actual) . "\n");
        exit(1);
    }
}

$allSlots = ['SIDEBAR_ABOVE_EDUCATORS', 'HOMEPAGE_AFTER_VIDEOS', 'POST_VIDEO_UNDER_HERO'];

// 1. Slot mapping covers all 3 confirmed HEC placements
assert_eq(hectv_ad_placement_slot_map(), [
    'SIDEBAR_ABOVE_EDUCATORS' => 'sidebar_above_educators',
    'HOMEPAGE_AFTER_VIDEOS'   => 'homepage_after_videos',
    'POST_VIDEO_UNDER_HERO'   => 'post_video_under_hero',
], 'slot map matches the 3 confirmed placements');

// 2. Filled creatives for each slot pass normalization & keep impressionId null when tracking disabled
$validBase = [
    'id'           => 'ad-101',
    'status'       => 'publish',
    'expired'      => false,
    'imageUrl'     => 'https://hec-wp-staging.ytadvisors.com/wp-content/uploads/ad.png',
    'imageWidth'   => 300,
    'imageHeight'  => 250,
    'alt'          => 'Sponsor banner',
    'targetUrl'    => 'https://hecmedia.org/support/',
    'label'        => 'Sponsored',
    'impressionId' => 'should-stay-null-while-tracking-off',
];

foreach (['Sponsored', 'Underwriter', 'Supported'] as $idx => $allowedLabel) {
    $slot = $allSlots[$idx];
    $rows = hectv_resolve_ad_placements([$slot], function () use ($validBase, $allowedLabel) {
        return array_merge($validBase, ['label' => $allowedLabel]);
    });
    assert_eq(count($rows), 1, "one row returned for {$slot}");
    assert_eq($rows[0]['slot'], $slot, "slot preserved for {$slot}");
    assert_eq($rows[0]['ad']['label'], $allowedLabel, "label accepted: {$allowedLabel}");
    assert_eq($rows[0]['ad']['impressionId'], null, "impressionId stays null while tracking is off");
}

// 3. Empty slot returns ad: null, never throws
$emptyRows = hectv_resolve_ad_placements($allSlots, function () { return null; });
assert_eq(count($emptyRows), 3, 'all 3 empty slots returned');
foreach ($emptyRows as $row) {
    assert_eq($row['ad'], null, "empty slot {$row['slot']} returns ad: null");
}

// 4. Missing or invalid label still fails closed (no default 'Advertisement'), while explicit 'None' emits label: null
foreach (['', null, 'Advertisement', 'Promo', 'Ad'] as $badLabel) {
    $res = hectv_normalize_ad_creative(array_merge($validBase, ['label' => $badLabel]));
    assert_eq($res, null, "invalid/missing label returns null");
}
assert_eq(hectv_normalize_ad_creative(array_merge($validBase, ['label' => 'None'])), null, 'None without confirmation returns null');
foreach ([false, null, '', '0', '1', 1] as $notConfirmed) {
    $res = hectv_normalize_ad_creative(array_merge($validBase, ['label' => 'None', 'noneConfirmed' => $notConfirmed]));
    assert_eq($res, null, 'None needs noneConfirmed to be exactly true');
}
$noneRes = hectv_normalize_ad_creative(array_merge($validBase, ['label' => 'None', 'noneConfirmed' => true]));
assert_eq(is_array($noneRes), true, "explicit None label normalizes to valid creative");
assert_eq($noneRes['label'], null, "explicit None label emits GraphQL label: null");

// 5. Amendment 2: missing or whitespace alt returns ad: null without error
foreach (['', '   ', null] as $badAlt) {
    $rows = hectv_resolve_ad_placements(['SIDEBAR_ABOVE_EDUCATORS'], function () use ($validBase, $badAlt) {
        return array_merge($validBase, ['alt' => $badAlt]);
    });
    assert_eq($rows[0]['ad'], null, 'missing alt returns ad: null');
}

// 6. Amendment 3: non-http/https targetUrl returns ad: null
foreach (['javascript:alert(1)', 'data:text/html,hi', 'ftp://example.com/ad', '/relative/path', ''] as $badUrl) {
    $res = hectv_normalize_ad_creative(array_merge($validBase, ['targetUrl' => $badUrl]));
    assert_eq($res, null, "non-http targetUrl '{$badUrl}' returns null");
}

// 7. Unpublished or expired ads return ad: null
assert_eq(hectv_normalize_ad_creative(array_merge($validBase, ['status' => 'draft'])), null, 'draft ad returns null');
assert_eq(hectv_normalize_ad_creative(array_merge($validBase, ['expired' => true])), null, 'expired ad returns null');

// 8. Fetcher exception fails closed to ad: null (never errors)
$errRows = hectv_resolve_ad_placements(['HOMEPAGE_AFTER_VIDEOS'], function () {
    throw new RuntimeException('boom');
});
assert_eq($errRows[0]['ad'], null, 'resolver exception fails closed to ad: null');

// 9. Shared fixture file validates cleanly against the exact contract
$fixturePath = __DIR__ . '/../fixtures/ad-placements.json';
$fixture = json_decode((string) file_get_contents($fixturePath), true);
assert_eq(is_array($fixture), true, 'shared fixture JSON parses');
assert_eq(count($fixture['allPopulated']['data']['adPlacements']), 3, 'allPopulated has 3 rows');
assert_eq($fixture['mixed']['data']['adPlacements'][1]['ad'], null, 'mixed has empty middle slot');
assert_eq($fixture['allEmpty']['data']['adPlacements'][0]['ad'], null, 'allEmpty has null ads');
foreach ($fixture['allPopulated']['data']['adPlacements'] as $row) {
    $normalized = hectv_normalize_ad_creative($row['ad']);
    assert_eq($normalized, $row['ad'], "fixture row {$row['slot']} satisfies strict contract");
}

// 10. No hardcoded 32-hex license key or wp-admin URL in mu-plugin
$muSrc = (string) file_get_contents(__DIR__ . '/../wp-content/mu-plugins/hectv-ad-placements.php');
assert_eq(preg_match('/[0-9a-f]{32}/i', $muSrc), 0, 'no hardcoded 32-hex license key in mu-plugin');
assert_eq(strpos($muSrc, 'wp-admin'), false, 'no wp-admin URL in mu-plugin');

// 11. None confirmation: save, reload, render and serve through the real fetcher
$metaStore = [];
function get_post_meta($id, $key, $single = false) { return $GLOBALS['metaStore'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['metaStore'][$id][$key] = $value; return true; }
function delete_post_meta($id, $key) { unset($GLOBALS['metaStore'][$id][$key]); return true; }
function wp_verify_nonce($nonce, $action) { return $nonce === 'good' && $action === 'hectv_ad_disclosure_save'; }
function wp_get_attachment_image_src($id, $size) { return ['https://hec-wp-staging.ytadvisors.com/wp-content/uploads/ad.png', 300, 250]; }
function wp_advads_get_placement($slug) {
    return new class {
        public function get_status() { return 'publish'; }
        public function get_item_object() {
            return new class {
                public function get_id() { return 7; }
                public function get_status() { return 'publish'; }
                public function is_expired() { return false; }
                public function get_image_id() { return 70; }
                public function get_image_alt() { return 'Sponsor banner'; }
                public function get_url() { return 'https://hecmedia.org/support/'; }
            };
        }
    };
}
function save_disclosure(array $fields, string $nonce = 'good'): void {
    $_POST = array_merge(['hectv_ad_disclosure_nonce' => $nonce], $fields);
    hectv_save_ad_disclosure_meta_box(7);
    $_POST = [];
}
function served_ad() { return hectv_resolve_ad_placements(['SIDEBAR_ABOVE_EDUCATORS'])[0]['ad']; }
function rendered_box(): string {
    ob_start();
    hectv_render_ad_disclosure_meta_box((object) ['ID' => 7]);
    return (string) ob_get_clean();
}

$tickText = 'This is an unpaid HEC house promo, or the banner itself says Advertisement or Sponsored.';
assert_eq(substr_count(rendered_box(), $tickText), 1, 'editor sees the approved tick wording once');
assert_eq(strpos(rendered_box(), 'checked="checked"'), false, 'new ad is never pre-ticked');

save_disclosure(['hectv_ad_disclosure_label' => 'None']);
assert_eq(served_ad(), null, 'None saved without the tick is not served');
assert_eq(strpos(rendered_box(), 'checked="checked"'), false, 'None without the tick is not shown as ticked');

save_disclosure(['hectv_ad_disclosure_label' => 'None', 'hectv_ad_none_confirmed' => '1']);
$served = served_ad();
assert_eq(is_array($served), true, 'None saved with the tick is served');
assert_eq($served['label'], null, 'None saved with the tick emits label: null');
assert_eq(array_key_exists('noneConfirmed', $served), false, 'confirmation is not exposed in the creative');
assert_eq(substr_count(rendered_box(), 'checked="checked"'), 1, 'saved tick is shown when the ad is reopened');

save_disclosure(['hectv_ad_disclosure_label' => 'Sponsored'], 'bad');
assert_eq(served_ad()['label'], null, 'bad nonce changes nothing');

save_disclosure(['hectv_ad_disclosure_label' => 'Sponsored', 'hectv_ad_none_confirmed' => '1']);
assert_eq(served_ad()['label'], 'Sponsored', 'named label is served as before');
assert_eq(get_post_meta(7, HECTV_AD_NONE_CONFIRMED_META_KEY, true), '', 'a tick sent with a named label is not stored');

save_disclosure(['hectv_ad_disclosure_label' => 'None']);
assert_eq(served_ad(), null, 'returning to None needs a fresh tick');

echo "HEC ad-placements backend contract tests passed (12/12).\n";
