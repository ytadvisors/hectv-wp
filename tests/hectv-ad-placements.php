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
$noneRes = hectv_normalize_ad_creative(array_merge($validBase, ['label' => 'None']));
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

// 11. Tracking stays default-off; impressionId passes through only when trackingEnabled is explicitly true
assert_eq(hectv_ad_tracking_enabled(), false, 'tracking defaults to disabled');
$trackedRes = hectv_normalize_ad_creative(array_merge($validBase, [
    'trackingEnabled' => true,
    'impressionId'    => '31177:31178:0123456789abcdef0123',
]));
assert_eq($trackedRes['impressionId'], '31177:31178:0123456789abcdef0123', 'impressionId emitted when trackingEnabled is true');

// 12. Global + per-post blog ad placement normalization and disable precedence
assert_eq(hectv_ad_normalize_position('percent', 33), ['unit' => 'percent', 'value' => 33.0], 'percent normalizes cleanly');
assert_eq(hectv_ad_normalize_position('percent', 150), ['unit' => 'percent', 'value' => 100.0], 'percent clamps at 100');
assert_eq(hectv_ad_normalize_position('inches', 2.4), ['unit' => 'inches', 'value' => 2.5], 'inches rounds to 0.5 steps');
assert_eq(hectv_ad_normalize_position('inches', 20), ['unit' => 'inches', 'value' => 12.0], 'inches clamps at 12');

$defaultResolved = hectv_ad_resolve_post_settings_from_raw(['unit' => 'percent', 'value' => 33], null);
assert_eq($defaultResolved, [
    'disablePostAd'    => false,
    'disableSidebarAd' => false,
    'positionMode'     => 'default',
    'positionUnit'     => 'percent',
    'positionValue'    => 33.0,
], 'missing post falls back cleanly to global default');

$customResolved = hectv_ad_resolve_post_settings_from_raw(['unit' => 'percent', 'value' => 33], [
    '_advads_ad_settings' => ['disable_ads' => 1],
    '_hec_ad_disable_sidebar' => '1',
    '_hec_ad_position_mode' => 'custom',
    '_hec_ad_position_unit' => 'inches',
    '_hec_ad_position_value' => '2.5',
]);
assert_eq($customResolved, [
    'disablePostAd'    => true,
    'disableSidebarAd' => true,
    'positionMode'     => 'custom',
    'positionUnit'     => 'inches',
    'positionValue'    => 2.5,
], 'per-post custom inches and disable flags override cleanly');

// 13. Unknown unit falls back to percent: 33.0 (does not carry unknown numeric value)
assert_eq(hectv_ad_normalize_position('paragraphs', 5), ['unit' => 'percent', 'value' => 33.0], 'unknown unit falls back to 33%');
assert_eq(hectv_ad_normalize_position(null, 80), ['unit' => 'percent', 'value' => 33.0], 'null unit falls back to 33%');

// 14. Non-array or unrelated _advads_ad_settings keys are handled defensively without throwing or clobbering
$weirdAdvads = hectv_ad_resolve_post_settings_from_raw(['unit' => 'percent', 'value' => 33], [
    '_advads_ad_settings' => 'opaque-future-format',
    '_hec_ad_disable_post' => '0',
]);
assert_eq($weirdAdvads['disablePostAd'], false, 'non-array _advads_ad_settings handled safely');
$unrelatedAdvads = hectv_ad_resolve_post_settings_from_raw(['unit' => 'percent', 'value' => 33], [
    '_advads_ad_settings' => ['disable_ads' => 0, 'disable_the_content' => 1, 'future_flag' => 'keep'],
    '_hec_ad_disable_post' => '1',
]);
assert_eq($unrelatedAdvads['disablePostAd'], true, 'HEC disable flag works independently without modifying plugin meta');
assert_eq(strpos($muSrc, "update_post_meta(\$postId, '_advads_ad_settings'"), false, 'HEC metabox save never overwrites Advanced Ads private _advads_ad_settings');

echo "HEC ad-placements backend contract tests passed (11/11).\n";
