<?php
declare(strict_types=1);

// Saving the post box while Advanced Ads suppresses ads must not create HEC suppression.
$GLOBALS['meta'] = [];
function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$key] = $value; return true; }
function get_option($key, $default = false) { return $default; }
function wp_nonce_field($a, $b) {}
function wp_verify_nonce($a, $b) { return true; }
function checked($on) { if ($on) { echo "checked='checked'"; } }
function esc_html($s) { return htmlspecialchars((string) $s); }
function esc_attr($s) { return htmlspecialchars((string) $s); }
function esc_url($s) { return (string) $s; }

require_once __DIR__ . '/../wp-content/mu-plugins/hectv-ad-placements.php';

function check(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$label}\n"); exit(1); }
}

function render_box(): string {
    ob_start();
    hectv_render_post_ad_placement_meta_box((object) ['ID' => 1]);
    return (string) ob_get_clean();
}

function save_as_rendered(string $html): void {
    $_POST = ['hectv_post_ad_placement_nonce' => 'n'];
    if (preg_match('/name="hectv_ad_disable_post" value="1" checked/', $html)) {
        $_POST['hectv_ad_disable_post'] = '1';
    }
    hectv_save_post_ad_placement_meta_box(1);
}

$note = 'also turned off for this post in Advanced Ads';

$GLOBALS['meta'] = ['_advads_ad_settings' => ['disable_ads' => 1]];
$html = render_box();
check(strpos($html, $note) !== false, 'plugin suppression is shown');
save_as_rendered($html);
check($GLOBALS['meta'][HECTV_AD_META_DISABLE_POST] === '0', 'save under plugin suppression stores no HEC suppression');

$GLOBALS['meta']['_advads_ad_settings'] = ['disable_ads' => 0];
$html = render_box();
check(strpos($html, $note) === false, 'note goes away after re-enable');
check(strpos($html, 'value="1" checked') === false, 'box stays unticked after re-enable');

$GLOBALS['meta'] = [HECTV_AD_META_DISABLE_POST => '1'];
save_as_rendered(render_box());
check($GLOBALS['meta'][HECTV_AD_META_DISABLE_POST] === '1', 'HEC suppression survives a save');

echo "HEC ad post meta box test passed\n";
